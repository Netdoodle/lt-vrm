<?php
/**
 * LT-VRM — Risk Scoring Engine (0–1000)
 *
 * Low score = dangerous · High score = secure.
 *
 * The composite score is a transparent weighted model over six factors,
 * each first normalized to 0–100 (100 = best possible):
 *
 *   Factor                  Weight   Where it comes from
 *   ---------------------   ------   -------------------------------------
 *   Assessment results        25%    Latest approved assessment score
 *   Breach exposure           20%    Count/severity/recency of breaches
 *   Digital footprint         15%    pass/warn/fail hygiene checks
 *   Adverse media             10%    Relevant negative news (severity-weighted)
 *   Compliance health         15%    Valid docs + contract clauses + open issues
 *   Inherent criticality      15%    Onboarding inherent-risk questionnaire
 *
 * Composite = round( Σ(factor × weight) / coverage × 10 )  →  0–1000.
 * Bands: 0–399 Critical · 400–599 High · 600–749 Moderate · 750–899 Good · 900–1000 Excellent.
 *
 * Data honesty rules:
 *  - Demo-mode findings NEVER count. An external-intelligence factor (breach,
 *    footprint, news) with no real data is "not assessed" (null) and its weight
 *    is spread over the factors that do have data. "coverage" is the share of
 *    the model backed by real data.
 *  - Internal factors (assessment, compliance, inherent) always count: "never
 *    assessed" is a known gap, scored as neutral-50, not missing data.
 *  - Missing data must not inflate a score: below 60% coverage the score is
 *    capped at 749 (top of Moderate).
 *  - Hard caps override the average: sanctions "flagged" caps at 399 (Critical);
 *    an open critical issue caps at 599 (High).
 */

const VA_INTEL_FACTORS    = ['breach', 'footprint', 'news'];
const VA_MIN_COVERAGE     = 0.60;
const VA_LOW_COVERAGE_CAP = 749;
const VA_SANCTIONS_CAP    = 399;
const VA_CRITICAL_ISSUE_CAP = 599;
const VA_STALE_INTEL_DAYS = 365;

function risk_weights(): array {
    return ['assessment' => 0.25, 'breach' => 0.20, 'footprint' => 0.15,
            'news' => 0.10, 'compliance' => 0.15, 'inherent' => 0.15];
}

/** When a vendor's live intelligence scan of this kind last ran (null = never live-scanned). */
function last_live_scan(int $vendorId, string $kind): ?string {
    $at = scalar("SELECT scanned_at FROM intel_scans WHERE vendor_id = ? AND kind = ? AND mode = 'live'", [$vendorId, $kind]);
    return $at ? (string)$at : null;
}

/** Compute all factor scores (0-100 each, null = not assessed) for a vendor. */
function risk_factors(int $vendorId): array {
    $v = row('SELECT * FROM vendors WHERE id = ?', [$vendorId]);
    if (!$v) return [];

    // 1) Assessment: latest approved score WITH AGE DECAY.
    //    Real TPRM: due diligence has a shelf life. Full credit for 12 months,
    //    then the factor decays linearly toward neutral-50 ("unknown") by month 24.
    //    A 3-year-old approval should never still vouch for a vendor.
    $asRow = row("SELECT score, decided_at FROM assessments WHERE vendor_id = ? AND status = 'approved'
                  AND score IS NOT NULL ORDER BY decided_at DESC LIMIT 1", [$vendorId]);
    if ($asRow) {
        $score = (float)$asRow['score'];
        $months = $asRow['decided_at'] ? (time() - strtotime($asRow['decided_at'])) / 2629800 : 0;
        if ($months <= 12)      $assessment = $score;
        elseif ($months >= 24)  $assessment = 50.0;
        else                    $assessment = $score + (($months - 12) / 12) * (50.0 - $score);
    } else {
        $assessment = 50.0; // never assessed = unknown, not good
    }

    // 2) Breach exposure: start at 100, subtract per finding by severity, recency-weighted.
    //    Only live (HIBP) and analyst-entered findings count. Without either, not assessed.
    $realBreaches = rows("SELECT severity, breach_date, dark_web_mentions FROM breach_findings
                          WHERE vendor_id = ? AND source <> 'demo'", [$vendorId]);
    $breach = ($realBreaches || last_live_scan($vendorId, 'breach')) ? 100.0 : null;
    foreach ($realBreaches as $b) {
        $penalty = ['low' => 5, 'medium' => 12, 'high' => 22, 'critical' => 35][$b['severity']] ?? 12;
        $ageYears = $b['breach_date'] ? max(0, (time() - strtotime($b['breach_date'])) / 31557600) : 1;
        $recency = $ageYears < 1 ? 1.0 : ($ageYears < 3 ? 0.7 : 0.4);   // old breaches hurt less
        $breach -= $penalty * $recency;
        $breach -= min(10, (int)$b['dark_web_mentions'] * 0.5);
    }
    if ($breach !== null) $breach = max(0, $breach);

    // 3) Footprint hygiene: pass=1, warn=0.5, fail=0 over real (non-demo) checks; none → not assessed.
    $fp = row("SELECT SUM(status='pass') p, SUM(status='warn') w, SUM(status='fail') f,
               COUNT(*) t FROM footprint_findings WHERE vendor_id = ? AND status <> 'info' AND is_demo = 0", [$vendorId]);
    $footprint = ($fp && (int)$fp['t'] > 0)
        ? (((int)$fp['p'] + 0.5 * (int)$fp['w']) / (int)$fp['t']) * 100
        : null;

    // 4) Adverse media: 100 minus severity-weighted relevant real items (analyst-dismissed items ignored).
    //    Assessed once a live scan ran or any real item exists; otherwise not assessed.
    $newsAssessed = last_live_scan($vendorId, 'news')
        || (int)scalar('SELECT COUNT(*) FROM news_items WHERE vendor_id = ? AND is_demo = 0', [$vendorId]) > 0;
    $news = $newsAssessed ? 100.0 : null;
    if ($newsAssessed) {
        foreach (rows("SELECT severity FROM news_items WHERE vendor_id = ? AND is_demo = 0
                       AND (relevant = 1 OR relevant IS NULL)", [$vendorId]) as $n) {
            $news -= ['low' => 4, 'medium' => 8, 'high' => 15][$n['severity']] ?? 8;
        }
        $news = max(0, $news);
    }

    // 5) Compliance health: documents valid + contract clauses + open issues.
    $score = 100.0;
    $expiredDocs = (int)scalar('SELECT COUNT(*) FROM documents WHERE vendor_id = ? AND expiry_date IS NOT NULL AND expiry_date < CURDATE()', [$vendorId]);
    $score -= min(30, $expiredDocs * 10);
    $con = row('SELECT clause_right_to_audit+clause_data_protection+clause_termination+clause_sla AS clauses
                FROM contracts WHERE vendor_id = ? AND status IN ("active","expiring")
                ORDER BY end_date DESC LIMIT 1', [$vendorId]);
    if ($con) { $score -= (4 - (int)$con['clauses']) * 5; }            // missing key clauses
    else      { $score -= 15; }                                        // no active contract at all
    $openIssues = rows("SELECT severity FROM issues WHERE vendor_id = ? AND status IN ('open','in_remediation','overdue')", [$vendorId]);
    foreach ($openIssues as $i) {
        $score -= ['low' => 3, 'medium' => 6, 'high' => 12, 'critical' => 20][$i['severity']] ?? 6;
    }
    $compliance = max(0, $score);

    // 6) Inherent criticality: invert the 0-100 inherent risk captured at onboarding.
    $inherent = max(0, 100 - (int)$v['inherent_risk']);

    $r = fn (?float $x) => $x === null ? null : round($x, 1);
    return [
        'assessment' => $r($assessment), 'breach' => $r($breach),
        'footprint'  => $r($footprint),  'news'   => $r($news),
        'compliance' => $r($compliance), 'inherent' => $r((float)$inherent),
    ];
}

/**
 * Full evaluation: factors, coverage, the uncapped weighted score, caps applied,
 * the final 0-1000 score, and plain-language notes for the analyst.
 */
function risk_evaluate(int $vendorId): array {
    $factors = risk_factors($vendorId);
    if (!$factors) return [];
    $v = row('SELECT tier, sanctions_status FROM vendors WHERE id = ?', [$vendorId]);

    $coverage = 0.0; $sum = 0.0;
    foreach (risk_weights() as $k => $w) {
        if ($factors[$k] === null) continue;
        $coverage += $w;
        $sum += $factors[$k] * $w;
    }
    $raw = $coverage > 0 ? (int)max(0, min(1000, round($sum / $coverage * 10))) : 500;

    $caps = [];
    if ($coverage < VA_MIN_COVERAGE) {
        $caps[] = ['cap' => VA_LOW_COVERAGE_CAP,
                   'reason' => 'Only ' . (int)round($coverage * 100) . '% of the model has real data — run live scans to lift this cap'];
    }
    if (($v['sanctions_status'] ?? '') === 'flagged') {
        $caps[] = ['cap' => VA_SANCTIONS_CAP, 'reason' => 'Vendor is flagged on a sanctions / watch list'];
    }
    $crit = (int)scalar("SELECT COUNT(*) FROM issues WHERE vendor_id = ? AND severity = 'critical'
                         AND status IN ('open','in_remediation','overdue')", [$vendorId]);
    if ($crit > 0) {
        $caps[] = ['cap' => VA_CRITICAL_ISSUE_CAP, 'reason' => $crit . ' open critical issue' . ($crit > 1 ? 's' : '')];
    }
    $score = $raw;
    foreach ($caps as $c) $score = min($score, $c['cap']);

    $notes = [];
    $missing = array_keys(array_filter($factors, fn ($x) => $x === null));
    if ($missing) {
        $notes[] = 'Not assessed (no live data): ' . implode(', ', $missing) . '. Demo-mode results never count toward the score.';
    }
    if (($v['sanctions_status'] ?? '') === 'unchecked' && in_array($v['tier'] ?? '', ['critical', 'high'], true)) {
        $notes[] = 'Sanctions status is unchecked for a ' . $v['tier'] . '-tier vendor.';
    }
    foreach (VA_INTEL_FACTORS as $k) {
        $at = last_live_scan($vendorId, $k);
        if ($at && strtotime($at) < time() - VA_STALE_INTEL_DAYS * 86400) {
            $notes[] = ucfirst($k) . ' data is over a year old (last live scan ' . substr($at, 0, 10) . ').';
        }
    }

    return ['factors' => $factors, 'coverage' => round($coverage, 2), 'raw' => $raw,
            'caps' => $caps, 'score' => $score, 'notes' => $notes];
}

/** Recompute, persist and return the composite 0-1000 score. */
function recompute_risk(int $vendorId): int {
    $eval = risk_evaluate($vendorId);
    if (!$eval) return 500;
    $composite = $eval['score'];

    $old = (int)scalar('SELECT risk_score FROM vendors WHERE id = ?', [$vendorId]);
    q('UPDATE vendors SET risk_score = ? WHERE id = ?', [$composite, $vendorId]);
    q('INSERT INTO risk_scores (vendor_id, score, breakdown) VALUES (?,?,?)',
      [$vendorId, $composite, json_encode($eval)]);

    if ($old && $composite < $old - 75) {
        $name = (string)scalar('SELECT name FROM vendors WHERE id = ?', [$vendorId]);
        add_alert($vendorId, 'score_drop', $name . ' risk score dropped from ' . $old . ' to ' . $composite, 'critical');
    }
    return $composite;
}

/** Human explanations of what is dragging a score down (worst factors first). */
function risk_drivers(array $factors): array {
    $labels = [
        'assessment' => 'Assessment results', 'breach' => 'Breach & dark-web exposure',
        'footprint' => 'Digital footprint hygiene', 'news' => 'Adverse media',
        'compliance' => 'Contract & document compliance', 'inherent' => 'Inherent criticality',
    ];
    $out = [];
    $factors = array_filter($factors, fn ($x) => $x !== null);
    asort($factors);
    foreach ($factors as $k => $v) {
        if ($v !== null && $v < 70) $out[] = ['label' => $labels[$k] ?? $k, 'value' => $v];
    }
    return array_slice($out, 0, 3);
}

<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_normalized_linear.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_near(float $a, float $b, string $label, float $eps = 0.0001): void
{
    if (abs($a - $b) > $eps) {
        fwrite(STDERR, "FAIL {$label} (got {$a}, expected {$b})\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_eq(string $a, string $b, string $label): void
{
    if ($a !== $b) {
        fwrite(STDERR, "FAIL {$label} (got '{$a}', expected '{$b}')\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// Ordinal mapping (Cao=4, Rất cao=5)
assert_near(ce_norm_map_level_to_value(4), 0.7, 'L0 Cao ordinal');
assert_near(ce_norm_map_level_to_value(5), 0.9, 'I0 Rất cao ordinal');
assert_near(ce_norm_map_ce_to_value('Yếu'), 0.3, 'CE Yếu label');
assert_near(ce_norm_map_ce_to_value('yeu'), 0.3, 'CE yeu ascii');

$calc = ce_norm_apply_ce(0.7, 0.9, 0.3, 0.3);
assert_near($calc['L_current'], 0.49, 'L_current');
assert_near($calc['I_current'], 0.63, 'I_current');
assert_near($calc['Score'], 0.3087, 'Score');

assert_eq(ce_norm_map_value_to_level(0.49), 'Trung bình', 'L label');
assert_eq(ce_norm_map_value_to_level(0.63), 'Cao', 'I label');
assert_eq(ce_norm_map_score_to_level(0.3087), 'Trung bình', 'Score label');

$leg = ce_norm_build_leg(4, 5, 0.3, 0.3, true);
assert_near((float) $leg['norm_L_current'], 0.49, 'leg L_current');
assert_near((float) $leg['norm_I_current'], 0.63, 'leg I_current');
assert_near((float) $leg['score'], 0.3087, 'leg score');
assert_eq((string) $leg['norm_L_label'], 'Trung bình', 'leg L label');
assert_eq((string) $leg['norm_I_label'], 'Cao', 'leg I label');
assert_eq((string) $leg['norm_score_label'], 'Trung bình', 'leg score label');

$disp = ce_norm_format_axis_display(0.49, 'Trung bình');
assert_true(strpos($disp, '0.49') !== false && strpos($disp, 'Trung bình') !== false, 'axis display numeric+label');

echo "All normalized linear CE tests passed.\n";

<?php
/**
 * Regression tests for Web Service CRS code normalization (Issue #109).
 *
 * Usage:
 *   php tests/ws_crs_normalization_test.php
 *   TWCC_LIVE_PROJ4_TEST=1 php tests/ws_crs_normalization_test.php
 */

require_once __DIR__ . '/../webapp/includes/functions/general.php';

$passed = 0;
$failed = 0;

function assertSameValue($expected, $actual, $label)
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label} (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")\n";
    }
}

function assertApprox($expected, $actual, $tolerance, $label)
{
    global $passed, $failed;
    if (abs($expected - $actual) <= $tolerance) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label} (expected {$expected} +/- {$tolerance}, got {$actual})\n";
    }
}

// 1. Unit tests for normalizeCrsCode()
$unitCases = array(
    'bare numeric EPSG code (Issue #109 input)' => array('32635', 'EPSG:32635'),
    'bare numeric EPSG code (output)' => array('23035', 'EPSG:23035'),
    'bare numeric EPSG code with surrounding whitespace' => array('  32635  ', 'EPSG:32635'),
    'already prefixed EPSG code' => array('EPSG:32635', 'EPSG:32635'),
    'double-colon EPSG code' => array('EPSG::32635', 'EPSG:32635'),
    'URL-encoded colon EPSG code' => array('EPSG%3A32635', 'EPSG:32635'),
    'malformed numeric with semicolon is not prefixed' => array('326;35', '32635'),
    'malformed numeric with parentheses is not prefixed' => array('32(635)', '32635'),
    'lowercase epsg prefix preserved' => array('epsg:32635', 'epsg:32635'),
    'named CRS WGS84' => array('WGS84', 'WGS84'),
    'named CRS GOOGLE' => array('GOOGLE', 'GOOGLE'),
    'SR-ORG authority code' => array('SR-ORG:8577', 'SR-ORG:8577'),
    'IGNF authority code' => array('IGNF:LAMB93', 'IGNF:LAMB93'),
    'empty string' => array('', ''),
    'invalid non-numeric CRS' => array('INVALID_CRS', 'INVALID_CRS'),
    'invalid numeric CRS still normalized to EPSG prefix' => array('99999999', 'EPSG:99999999'),
    'strips unsafe characters before normalization' => array("32635' OR '1'='1", '32635 OR 1=1'),
);

foreach ($unitCases as $label => $pair) {
    assertSameValue($pair[1], normalizeCrsCode($pair[0]), $label);
}

// 2. Integration tests with proj4php (when Composer vendor or PROJ4PHP_SRC is available)
$autoloadPath = __DIR__ . '/../webapp/includes/vendor/autoload.php';
$proj4SrcDir = getenv('PROJ4PHP_SRC');
$hasProj4 = false;

if (file_exists($autoloadPath)) {
    require_once $autoloadPath;
    $hasProj4 = class_exists('proj4php\\Proj4php');
} elseif ($proj4SrcDir && is_dir($proj4SrcDir)) {
    spl_autoload_register(function ($class) use ($proj4SrcDir) {
        $prefix = 'proj4php\\';
        if (strpos($class, $prefix) === 0) {
            $rel = str_replace('\\', '/', substr($class, strlen($prefix)));
            $file = rtrim($proj4SrcDir, '/\\') . '/' . $rel . '.php';
            if (file_exists($file)) {
                require_once $file;
            }
        }
    });
    $hasProj4 = class_exists('proj4php\\Proj4php');
}

if ($hasProj4) {
    $def32635 = '+proj=utm +zone=35 +datum=WGS84 +units=m +no_defs';
    $def23035 = '+proj=utm +zone=35 +ellps=intl +units=m +no_defs';

    $combos = array(
        'Issue #109: in=32635, out=EPSG:23035 (offline defs)' => array('32635', 'EPSG:23035'),
        'Prefixed: in=EPSG:32635, out=EPSG:23035 (offline defs)' => array('EPSG:32635', 'EPSG:23035'),
        'Bare numeric out: in=EPSG:32635, out=23035 (offline defs)' => array('EPSG:32635', '23035'),
        'Both bare numeric: in=32635, out=23035 (offline defs)' => array('32635', '23035'),
    );

    foreach ($combos as $label => $pair) {
        $proj4 = new \proj4php\Proj4php();
        $proj4->addDef('EPSG:32635', $def32635);
        $proj4->addDef('EPSG:23035', $def23035);

        $inCode = normalizeCrsCode($pair[0]);
        $outCode = normalizeCrsCode($pair[1]);

        $src = new \proj4php\Proj($inCode, $proj4);
        $dst = new \proj4php\Proj($outCode, $proj4);
        $pt = $proj4->transform($src, $dst, new \proj4php\Point(669184.554, 4549988.423));

        assertApprox(669190.15844325, $pt->x, 1e-4, $label . ' [x]');
        assertApprox(4550158.3289075, $pt->y, 1e-4, $label . ' [y]');
    }

    // Offline check: malformed numeric inputs must not resolve to preloaded EPSG:32635
    $offlineProj4 = new \proj4php\Proj4php();
    $offlineProj4->addDef('EPSG:32635', $def32635);
    assertSameValue(false, $offlineProj4->hasDef(normalizeCrsCode('326;35')), "Malformed '326;35' does not resolve to EPSG:32635");
    assertSameValue(false, $offlineProj4->hasDef(normalizeCrsCode('32(635)')), "Malformed '32(635)' does not resolve to EPSG:32635");

    // Optional live spatialreference.org resolution test
    if (getenv('TWCC_LIVE_PROJ4_TEST') === '1') {
        $liveCombos = array(
            'Issue #109 live lookup: in=32635, out=EPSG:23035' => array('32635', 'EPSG:23035'),
            'Live lookup: in=EPSG:32635, out=23035' => array('EPSG:32635', '23035'),
            'Live lookup: in=32635, out=23035' => array('32635', '23035'),
        );

        foreach ($liveCombos as $label => $pair) {
            $proj4 = new \proj4php\Proj4php();
            $src = new \proj4php\Proj(normalizeCrsCode($pair[0]), $proj4);
            $dst = new \proj4php\Proj(normalizeCrsCode($pair[1]), $proj4);
            $pt = $proj4->transform($src, $dst, new \proj4php\Point(669184.554, 4549988.423));

            assertApprox(669190.15844325, $pt->x, 1e-4, $label . ' [x]');
            assertApprox(4550158.3289075, $pt->y, 1e-4, $label . ' [y]');
        }

        // Invalid and malformed CRS codes must still fail cleanly
        foreach (array('INVALID_CRS', '99999999', '326;35', '32(635)') as $badCode) {
            $threw = false;
            try {
                $proj4 = new \proj4php\Proj4php();
                new \proj4php\Proj(normalizeCrsCode($badCode), $proj4);
            } catch (Exception $e) {
                $threw = (strpos($e->getMessage(), 'failed to load projection definition for:') !== false);
            }
            assertSameValue(true, $threw, "Invalid/malformed CRS '{$badCode}' throws expected proj4php error");
        }
    }
} else {
    echo "SKIP: proj4php not installed (run composer install in webapp/includes or set PROJ4PHP_SRC)\n";
}

echo "\nSummary: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);

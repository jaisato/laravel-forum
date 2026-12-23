<?php

declare(strict_types=1);

/**
 * Filament 5 still targets OpenSpout 4. GHSA-84qc-g7hh-cwgg is fixed only in
 * OpenSpout 5.16.1+, and 4.x will not receive a patch. The lockfile therefore
 * installs 5.16.2 (aliased so Filament's ^4.23 constraint still resolves).
 *
 * OpenSpout 5 changed Row::fromValues(): the second argument is a row height,
 * not a Style. Filament 6 already calls fromValues() / fromValuesWithStyles()
 * the way v5 expects. Until Filament 5 ships the same change, rewrite that
 * one method after Composer dumps the autoloader.
 *
 * Safe to run repeatedly: a no-op once the vendor file already matches v5,
 * or once Filament itself has been upgraded.
 */
$exporter = dirname(__DIR__).'/vendor/filament/actions/src/Exports/Exporter.php';

if (! is_file($exporter)) {
    return;
}

$source = file_get_contents($exporter);

if ($source === false) {
    fwrite(STDERR, "Unable to read {$exporter}\n");
    exit(1);
}

$legacy = '        return Row::fromValues($values, $style);';
$replacement = <<<'PHP'
        if (! $style instanceof Style) {
            return Row::fromValues($values);
        }

        return Row::fromValuesWithStyles($values, array_fill_keys(array_keys($values), $style));
PHP;

if (! str_contains($source, $legacy)) {
    return;
}

$patched = str_replace($legacy, $replacement, $source, $count);

if ($count !== 1) {
    fwrite(STDERR, "Expected to patch Filament Exporter::makeXlsxRow() once, patched {$count} times.\n");
    exit(1);
}

if (file_put_contents($exporter, $patched) === false) {
    fwrite(STDERR, "Unable to write {$exporter}\n");
    exit(1);
}

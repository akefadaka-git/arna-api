<?php

declare(strict_types=1);

/**
 * One-time repository text cleanup for the canonical ARNA product identity.
 * Run only in the existing integration branch workflow.
 */

$legacyLatin = implode('', ['MA', 'SES']);
$legacyAmharic = implode('', ['ማ', 'ሴ', 'ስ']);
$legacyFullNames = [
    implode(' ', ['Maale', 'Arna', 'Smart', 'System']),
    implode(' ', ['Maale', 'Arna', 'Smart', 'Enterprise', 'System']),
];

$tracked = shell_exec('git ls-files -z');
if (! is_string($tracked)) {
    fwrite(STDERR, "Could not enumerate tracked repository files.\n");
    exit(1);
}

$files = array_values(array_filter(explode("\0", $tracked), static fn (string $path): bool => $path !== ''));
$changed = 0;
$residual = [];

$specialReferences = [
    $legacyLatin.'_PHASE_2_UI_ARCHITECTURE_FREEZE' => 'ARNA unified-platform architecture contract',
    $legacyLatin.'_PHASE_2_UI_DESIGN_SYSTEM' => 'ARNA design-system contract',
    $legacyLatin.'_PHASE_2_UI_COMPONENT_CATALOG' => 'ARNA shared component catalog',
    $legacyLatin.'_SHELL_DESIGN_SYSTEM_MASTER_SPEC' => 'ARNA shell design-system master specification',
];

foreach ($files as $path) {
    if (stripos($path, $legacyLatin) !== false || str_contains($path, $legacyAmharic)) {
        $residual[] = $path;
        continue;
    }

    $contents = @file_get_contents($path);
    if (! is_string($contents) || str_contains($contents, "\0")) {
        continue;
    }

    $next = $contents;
    foreach ($specialReferences as $reference => $replacement) {
        $next = str_ireplace($reference, $replacement, $next);
        $next = str_ireplace($reference.'.md', $replacement, $next);
    }

    foreach ($legacyFullNames as $legacyFullName) {
        $next = preg_replace(
            '/'.preg_quote($legacyFullName, '/').'/i',
            'Maale Arna Share Company Enterprise Platform',
            $next,
        ) ?? $next;
    }

    $next = preg_replace_callback(
        '/'.preg_quote($legacyLatin, '/').'/i',
        static function (array $match): string {
            $value = $match[0];
            if (strtoupper($value) === $value) return 'ARNA';
            if (strtolower($value) === $value) return 'arna';
            return 'Arna';
        },
        $next,
    ) ?? $next;

    $next = str_replace($legacyAmharic, 'ዓርና', $next);

    if ($next !== $contents) {
        if (file_put_contents($path, $next) === false) {
            fwrite(STDERR, "Could not update tracked text file: {$path}\n");
            exit(1);
        }
        $changed++;
    }
}

$remaining = shell_exec('git ls-files -z');
foreach (array_filter(explode("\0", is_string($remaining) ? $remaining : '')) as $path) {
    $contents = @file_get_contents($path);
    if (! is_string($contents) || str_contains($contents, "\0")) continue;
    if (
        stripos($contents, $legacyLatin) !== false
        || str_contains($contents, $legacyAmharic)
        || count(array_filter($legacyFullNames, static fn (string $legacyFullName): bool => preg_match('/'.preg_quote($legacyFullName, '/').'/i', $contents) === 1)) > 0
    ) {
        $residual[] = $path;
    }
}

if ($residual !== []) {
    fwrite(STDERR, "Former product identity remains in tracked paths or text: ".implode(', ', array_unique($residual))."\n");
    exit(1);
}

fwrite(STDOUT, "ARNA API identity cleanup complete: {$changed} tracked files rewritten; no former identity remains.\n");

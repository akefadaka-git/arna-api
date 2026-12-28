<?php
declare(strict_types=1);

$planner = dirname(__DIR__, 2) . '/.github/scripts/plan-pr-validation.php';
if (!is_file($planner)) { fwrite(STDERR, "Planner not found: {$planner}\n"); exit(2); }

$cases = [
    'shareholder wallet finance scope' => [
        ['arna_core/src/Domains/Shareholder/Models/Shareholder.php','arna_core/src/Domains/Wallet/Services/WalletService.php','tests/Feature/DividendLifecycleTest.php','database/migrations/2026_12_01_000000_add_dividend_entries.php'],
        ['static-preflight','shareholder-wallet-finance','clean-install-migrations'],
    ],
    'unrelated documentation only' => [['README.md'], []],
    'workflow-only change' => [['.github/workflows/arna-admin-sso.yml'], []],
    'global runtime configuration' => [['composer.json'], ['static-preflight','clean-install-migrations','full-suite']],
    'global test harness selects full suite' => [['tests/TestCase.php'], ['static-preflight','full-suite']],
    'mysql config selects one integration gate' => [['.phpunit.mysql.consolidation.xml'], ['business-mysql-integration']],
    'generic migration selects only clean install' => [['database/migrations/2026_12_01_000000_add_reporting_index.php'], ['static-preflight','clean-install-migrations']],
    'shareholder migration selects shareholder gate' => [['database/migrations/2026_12_01_000000_add_dividend_entries.php'], ['static-preflight','clean-install-migrations','shareholder-wallet-finance']],
    'governance and shareholder share one mysql slot' => [
        ['arna_core/src/Domains/Governance/Models/Committee.php','arna_core/src/Domains/Shareholder/Models/Shareholder.php'],
        ['static-preflight','business-mysql-integration'],
    ],
];

function git(string $dir, string $args): void {
    exec('git -C '.escapeshellarg($dir).' '.$args.' 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException(implode("\n", $out));
}

function runCase(string $planner, array $files): array {
    $dir = sys_get_temp_dir().'/arna-plan-'.bin2hex(random_bytes(5));
    mkdir($dir, 0777, true);
    try {
        git($dir, 'init -q');
        git($dir, 'config user.email ci@example.invalid');
        git($dir, 'config user.name "ARNA CI Test"');
        mkdir($dir.'/.github/scripts', 0777, true);
        copy($planner, $dir.'/.github/scripts/plan-pr-validation.php');
        file_put_contents($dir.'/README.md', "base\n");
        git($dir, 'add .');
        git($dir, 'commit -qm base');
        $base = trim(shell_exec('git -C '.escapeshellarg($dir).' rev-parse HEAD'));
        foreach ($files as $file) {
            $path = $dir.'/'.$file;
            if (!is_dir(dirname($path))) mkdir(dirname($path), 0777, true);
            file_put_contents($path, "fixture\n");
        }
        git($dir, 'add -A');
        git($dir, 'commit -qm change');
        $head = trim(shell_exec('git -C '.escapeshellarg($dir).' rev-parse HEAD'));
        $cmd = 'cd '.escapeshellarg($dir).' && php '.escapeshellarg($dir.'/.github/scripts/plan-pr-validation.php').' '.escapeshellarg($base).' '.escapeshellarg($head);
        exec($cmd.' 2>&1', $out, $code);
        if ($code !== 0) throw new RuntimeException(implode("\n", $out));
        $json = json_decode(implode("\n", $out), true, 512, JSON_THROW_ON_ERROR);
        return array_column($json['gates'], 'gate');
    } finally {
        exec('rm -rf '.escapeshellarg($dir));
    }
}

$failed = 0;
foreach ($cases as $name => [$files, $expected]) {
    try {
        $actual = runCase($planner, $files);
        sort($actual);
        sort($expected);
        if ($actual !== $expected) {
            $failed++;
            fwrite(STDERR, "FAIL {$name}: expected ".json_encode($expected).", got ".json_encode($actual)."\n");
        } else {
            echo "PASS {$name}\n";
        }
    } catch (Throwable $error) {
        $failed++;
        fwrite(STDERR, "FAIL {$name}: {$error->getMessage()}\n");
    }
}
if ($failed > 0) {
    fwrite(STDERR, "{$failed} coordinator planner test(s) failed.\n");
    exit(1);
}
echo count($cases)." coordinator planner tests passed.\n";

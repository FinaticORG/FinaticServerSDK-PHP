<?php
// Smoke test against the Prism mock (mock/run.sh server). CI runs it.
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Finatic\Server\FinaticServer;

try {
    $finatic = new FinaticServer('mock-key', [
        'base_url' => getenv('FINATIC_BASE_URL') ?: 'http://127.0.0.1:4010',
        'max_retries' => 0,
    ]);
    $token = $finatic->getToken();
    $session = $finatic->startSession();
    $portalUrl = $finatic->getPortalUrl(['mode' => 'dark']);
    $accounts = FinaticServer::call(fn () => $finatic->accounts()->listAccounts())->getSuccess()->getData();
} catch (\Throwable $e) {
    fwrite(STDERR, 'SMOKE FAIL: ' . $e->getMessage() . "\n");
    exit(1);
}
if ($token !== 'ott_mock_123' || $session->sessionId !== 'sess_mock_123'
    || !str_contains($portalUrl, 'mode=dark') || count($accounts) !== 2) {
    fwrite(STDERR, "SMOKE FAIL: unexpected values $token {$session->sessionId} $portalUrl " . count($accounts) . "\n");
    exit(1);
}
echo "SMOKE OK php\n";

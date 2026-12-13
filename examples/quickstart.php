<?php
// Quick start: mint a token for a Client SDK, start a session, read accounts.
//
//   FINATIC_API_KEY=fntc_sandbox_... php examples/quickstart.php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Finatic\Server\FinaticServer;

$finatic = new FinaticServer((string) getenv('FINATIC_API_KEY'), ['environment' => FinaticServer::ENVIRONMENT_SANDBOX]);

// Browser/mobile Client SDKs: hand them this 90-second token, never the API key.
echo 'one-time token: ', $finatic->getToken(), "\n";

// Redirect flow: start a portal session, then send the user to Connect.
$finatic->startSession();
echo 'send the user to: ', $finatic->getPortalUrl(['mode' => 'dark']), "\n";

// After account.grant.created, start a session for that portal user and read.
$userId = getenv('FINATIC_USER_ID');
if (!$userId) {
    exit(0);
}
$session = $finatic->startSession($userId);
if (!$session->authenticated) {
    fwrite(STDERR, "session is {$session->status}, not authenticated\n");
    exit(1);
}
$accounts = FinaticServer::call(fn () => $finatic->accounts()->listAccounts())->getSuccess()->getData();
foreach ($accounts as $account) {
    echo 'account ', $account['accountId'], "\n";
    foreach ($finatic->iteratePositions($account['accountId']) as $position) {
        echo '  position ', $position->getSecurityId(), ' ', json_encode($position->getQuantity()), "\n";
    }
}

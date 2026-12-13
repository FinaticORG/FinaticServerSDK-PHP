<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

use Finatic\Server\Model\SessionResponseData;

/** Result of FinaticServer::startSession(). */
final class Session
{
    public function __construct(
        public readonly string $sessionId,
        public readonly string $companyId,
        /** Set only when authenticated. */
        public readonly ?string $userId,
        public readonly string $status,
        /** True for an active session carrying the server-authoritative user id; account reads need it. */
        public readonly bool $authenticated,
        public readonly bool $providedUserIdRejected,
        public readonly bool $portalConnectionManagementPending,
        public readonly SessionResponseData $raw,
    ) {
    }
}

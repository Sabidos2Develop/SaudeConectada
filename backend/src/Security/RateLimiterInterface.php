<?php
declare(strict_types=1);
namespace SaudeConectada\Backend\Security;
interface RateLimiterInterface
{
    public function consume(string $bucket, string $subject, int $maximumAttempts, int $windowSeconds, int $blockSeconds): bool;
}

<?php
declare(strict_types=1);
namespace SaudeConectada\Backend\Persistence\Telemetry;
use RuntimeException;
final class TelemetryIdempotencyConflictException extends RuntimeException {}

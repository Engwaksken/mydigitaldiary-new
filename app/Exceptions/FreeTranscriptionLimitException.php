<?php

namespace App\Exceptions;

use App\Services\MeetingTranscriptionLimitService;
use RuntimeException;

/** The audio lies beyond what the free plan transcribes. */
class FreeTranscriptionLimitException extends RuntimeException
{
    public function __construct(string $message = MeetingTranscriptionLimitService::LIMIT_MESSAGE)
    {
        parent::__construct($message);
    }
}

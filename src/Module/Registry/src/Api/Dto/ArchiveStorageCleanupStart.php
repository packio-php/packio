<?php

declare(strict_types=1);

namespace Packio\Registry\Api\Dto;

/** The outcome of a request to delete the files of a report. */
enum ArchiveStorageCleanupStart
{
    case Started;

    /** A check or a cleanup is running. */
    case AlreadyRunning;

    /** The report is not the latest one, is older than 24 hours, has been used already or has no files. */
    case CheckRequired;
}

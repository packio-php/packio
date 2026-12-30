<?php

declare(strict_types=1);

namespace Packio\Registry\Api\Dto;

enum ArchiveStorageStatus: string
{
    case Never       = 'never';
    case Checking    = 'checking';
    case Ready       = 'ready';
    case Expired     = 'expired';
    case Cleaning    = 'cleaning';
    case Cleaned     = 'cleaned';
    case Failed      = 'failed';
    case Interrupted = 'interrupted';
}

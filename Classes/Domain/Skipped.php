<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

/**
 * Why chosen matches were not replaced
 */
enum Skipped: string
{
    case Missing = 'missing';
    case Changed = 'changed';
    case TooLong = 'tooLong';
    case UnsafeLink = 'unsafeLink';
    case Denied = 'denied';
    case Failed = 'failed';
}

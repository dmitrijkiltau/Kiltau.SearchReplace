<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * A regular expression that cannot be run on a text, such as one that backtracks too much
 */
#[Flow\Proxy(false)]
final class InvalidExpression extends \RuntimeException
{
}

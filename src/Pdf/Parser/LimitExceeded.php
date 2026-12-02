<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/** A resource limit was hit; $kind is 'bytes', 'pages', 'seconds' or 'stream'. */
final class LimitExceeded extends PdfException
{
    public function __construct(string $message, public readonly string $kind)
    {
        parent::__construct($message);
    }
}

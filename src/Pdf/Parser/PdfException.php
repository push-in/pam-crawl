<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/** Raised for unreadable / unsupported PDFs and exceeded resource limits. */
class PdfException extends \RuntimeException
{
}

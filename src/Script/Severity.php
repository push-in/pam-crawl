<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

enum Severity: string
{
    case Error = 'error';
    case Warning = 'warning';
    case Info = 'info';
}

<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

enum ErrorType: string
{
    case Syntax = 'syntax';
    case Semantic = 'semantic';
    case Runtime = 'runtime';
}

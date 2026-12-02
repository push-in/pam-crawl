<?php

declare(strict_types=1);

namespace Pam\Crawl\Frontier;

enum Strategy: int
{
    case BreadthFirst = 1;
    case DepthFirst = 2;
    case BestFirst = 3;
}

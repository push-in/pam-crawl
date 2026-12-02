<?php

declare(strict_types=1);

namespace Pam\Crawl\Render;

enum RenderMode: int
{
    /** Plain HTTP only. */
    case Never = 0;
    /** HTTP first; render only app shells, bot walls and hosts learned to need it. */
    case Auto = 1;
    /** Render every page (crawl4ai's default behaviour). */
    case Always = 2;
}

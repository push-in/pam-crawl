<?php

/**
 * 24 - C4A-Script (crawl4ai's browser automation DSL) compiled to JavaScript.
 *      Compiling needs no browser; running the script needs pushinbr/pam-crawl-browser
 *      (->script($c4a) on a crawler).
 *
 * Run:      pam examples/24-c4a-script.php
 * Expected: the JavaScript generated for a small login + scroll script, then a script
 *           with a typo and the compiler's error (code, line, column, suggestion).
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Script\C4a;

$script = <<<'C4A'
    # accept cookies if a banner is shown, log in, then load more items
    SETVAR user = "demo"
    PROC login
      SET `#username` $user
      SET `#password` "secret"
      CLICK `input[type=submit]`
    ENDPROC
    IF (EXISTS `.cookie-banner`) THEN CLICK `.cookie-banner .accept`
    WAIT `#username` 10
    login
    REPEAT (SCROLL DOWN 500, 3)
    C4A;

$result = C4a::compile($script);
printf("compiled: %s, %d JavaScript statements\n\n", $result->success ? 'yes' : 'no', count($result->js()));
foreach ($result->js() as $i => $js) {
    printf("%2d  %s\n", $i + 1, mb_strimwidth(preg_replace('/\s+/', ' ', $js) ?? '', 0, 110, '...'));
}

echo "\n== a script with an error\n";
$broken = C4a::compile("WAIT `#feed` 5\nCLIK `.load-more`\nSCROLL DOWN 300");
echo $broken->success ? "unexpectedly compiled\n" : $broken->firstError()?->formattedMessage()."\n";

// To run it in a real (headless) browser, with the plugin installed:
//   $page = Crawl::url('https://quotes.toscrape.com/login')->script($script)->get();

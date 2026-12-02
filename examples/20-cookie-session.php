<?php

/**
 * 20 - Cookie sessions: cookies set by one response are sent on later requests, and a
 *      cookie jar file carries them to a later crawl (log in once, crawl authenticated).
 *
 * Run:      pam examples/20-cookie-session.php
 * Expected: httpbin echoes the cookies it received: none without a session, the cookies
 *           it set when a session is used, and the same cookies again from the jar file.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;

$jar = sys_get_temp_dir().'/pam-crawl-example-20.cookies';
@unlink($jar);

$cookies = static fn (\Pam\Crawl\Page $p): string => json_encode($p->json['cookies'] ?? null) ?: '?';

// 1) Without a session: the cookie set by the first request is forgotten
Crawl::url('https://httpbin.org/cookies/set?theme=dark')->get();
echo "no session:        ", $cookies(Crawl::url('https://httpbin.org/cookies')->get()), "\n";

// 2) With a session: /cookies/set answers with Set-Cookie and redirects to /cookies
$page = Crawl::url('https://httpbin.org/cookies/set?theme=dark&visitor=demo-42')->session($jar)->get();
echo "same session:      ", $cookies($page), "  (after redirect to ", parse_url($page->finalUrl, PHP_URL_PATH), ")\n";

// 3) A later crawl (another run, another process) reuses the jar file
$page = Crawl::url('https://httpbin.org/cookies')->session($jar)->get();
echo "from the jar file: ", $cookies($page), "\n";

// Static cookies can also be sent without a session:
echo "->cookies([...]):  ", $cookies(Crawl::url('https://httpbin.org/cookies')->cookies(['lang' => 'en'])->get()), "\n";

@unlink($jar);

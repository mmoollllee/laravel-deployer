<?php

namespace Mmoollllee\LaravelDeployer\Webserver;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Checks the web server in front of a Laravel site the way a visitor meets it:
 * over HTTP, from outside.
 *
 * Reading the vhost configuration instead is not an option on the hosts this
 * package is for. On Plesk the generated Apache and Nginx files are symlinks into
 * /var/www/vhosts/system/<domain>/conf, a folder owned by root:psaserv with mode
 * 0750 — closed to the subscription's system user, which is the only account a
 * deploy has. Probing also asks the question that matters, whichever of Apache
 * or Nginx answers: what does the host actually serve?
 *
 * The checks follow from how a Laravel site goes wrong at the web server:
 *
 * - the document root is the project folder instead of public/, which serves
 *   .env, .git and vendor/ to anyone (the one that matters most);
 * - plain HTTP is not sent on to HTTPS, or the certificate is about to lapse;
 * - a missing front-controller rewrite, so only `/` works;
 * - a folder listing where an index should be;
 * - the site runs on another PHP than the deploy pins;
 * - the page's own stylesheets and scripts do not load, come with the wrong MIME
 *   type, uncompressed, or without a long cache although their file name carries a
 *   hash — the cache header of a fingerprinted asset is what keeps a repeat visit
 *   from downloading the site again;
 * - the app builds http:// URLs behind the proxy (mixed content, cookies without
 *   Secure), which is what a proxy the app does not trust looks like;
 * - versions, the missing HSTS and security headers, and a second host (www) that
 *   serves the site as well, as warnings.
 *
 * Only the origin of the URL counts — scheme, host and port. A site in a
 * sub-folder has no document root of its own to get wrong.
 *
 * One instance checks one URL once.
 */
final class WebserverCheck
{
    /**
     * Files that must never be served, each with a pattern that only the real file
     * matches. The pattern, not the status code, decides: a CMS with a catch-all
     * route answers 200 to any path, and that page is not a leak.
     *
     * @var array<string, string>
     */
    private const HIDDEN_FILES = [
        '/.env' => '/^\s*(?:APP|DB|MAIL|REDIS)_[A-Z_]+\s*=/m',
        '/.git/HEAD' => '/^ref: refs\//',
        '/.git/config' => '/^\[core\]/m',
        '/composer.json' => '/"require"\s*:/',
        '/composer.lock' => '/"content-hash"\s*:/',
        '/artisan' => '/^#!.*\bphp\b|Illuminate\\\\Foundation\\\\Application/m',
        '/vendor/composer/installed.json' => '/"packages"\s*:/',
        '/storage/logs/laravel.log' => '/^\[\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/m',
        '/database/database.sqlite' => '/^SQLite format 3/',
    ];

    /** Folders that exist under public/ and must not list their content. */
    private const LISTING_PATHS = ['/build/', '/storage/'];

    /** HSTS below this many seconds (180 days) is barely a commitment. */
    private const HSTS_MIN_SECONDS = 15552000;

    /** Days of certificate validity left: a Let's Encrypt renewal starts at 30. */
    private const TLS_FAIL_DAYS = 7;

    private const TLS_WARN_DAYS = 21;

    /** How much of a response is read — an exposed laravel.log can be gigabytes. */
    private const PEEK_BYTES = 4096;

    /** How much of the home page is read to find its assets and links. */
    private const PAGE_BYTES = 262144;

    /** Assets looked at: the first few stylesheets and scripts of the page. */
    private const ASSET_LIMIT = 6;

    /** A fingerprinted asset cached for less than a week is fetched again too often. */
    private const ASSET_MIN_MAX_AGE = 604800;

    /** Below this size a response is not worth compressing, and servers skip it. */
    private const COMPRESSION_MIN_BYTES = 1024;

    /** @var list<Finding> */
    private array $findings = [];

    private bool $verifyTls = true;

    /** The path the home page was finally read from, after redirects on the host itself. */
    private string $homePath = '/';

    /**
     * Every Set-Cookie line of the home page's answers, redirects included.
     *
     * @var list<string>
     */
    private array $homeCookies = [];

    private string $scheme;

    private string $host;

    private ?int $port;

    /**
     * @param  ?string  $expectedPhp  PHP "major.minor" the site is meant to run on; null skips the comparison
     * @param  ?string  $healthPath  A route the app answers with 200, to prove URL rewriting reaches index.php; null skips it
     */
    public function __construct(
        string $url,
        private readonly TlsCertificate $tls,
        private readonly int $timeout = 10,
        private readonly ?string $expectedPhp = null,
        private readonly ?string $healthPath = '/up',
    ) {
        $parts = parse_url($url);

        if (! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true) || empty($parts['host'])) {
            throw new RuntimeException("Not a usable URL: {$url} (expected e.g. https://example.com)");
        }

        $this->scheme = $parts['scheme'];
        $this->host = $parts['host'];
        $this->port = $parts['port'] ?? null;
    }

    /**
     * @return list<Finding>
     */
    public function run(): array
    {
        $this->findings = [];

        try {
            $this->checkScheme();
            $this->checkCertificate();

            $this->homePath = '/';
            $this->homeCookies = [];

            $home = $this->fetchHome($trail);

            $this->add(Status::Pass, 'Site answers', implode(' → ', $trail));

            $this->checkHttpRedirect();

            if ($this->redirectsAway($home)) {
                return $this->findings;
            }

            $this->checkCanonicalHost();
            $this->checkHeaders($home);
            $this->checkCookies();

            // Read decoded: the raw one above stays compressed, to see how it came.
            $page = $this->peek($this->get($this->homePath), self::PAGE_BYTES);

            $this->checkAssets($page);
            $this->checkMixedContent($page);
            $this->checkHiddenFiles();
            $this->checkListings();
            $this->checkFrontController();
            $this->checkPhpVersion($home);
        } catch (ConnectionException $e) {
            // The first request failing means nothing else can be said; a later one
            // failing means the answers so far are all there is.
            $this->add(Status::Fail, 'Connection', $e->getMessage());
        }

        return $this->findings;
    }

    /**
     * Reads the home page, following the redirects that stay on the host — a
     * language prefix, a trailing slash — so the checks look at a page and not at
     * the redirect to it. A redirect to another host is left to redirectsAway().
     *
     * @param  list<string>|null  $trail  what was asked and answered, for the report
     */
    private function fetchHome(?array &$trail = null): Response
    {
        $trail = ['GET /'];
        $path = '/';

        for ($hops = 0; ; $hops++) {
            $response = $this->get($path, ['Accept-Encoding' => 'gzip, br'], ['decode_content' => false]);
            array_push($this->homeCookies, ...$response->toPsrResponse()->getHeader('Set-Cookie'));

            $next = $this->hostRedirectPath($response);

            if ($next === null || $hops >= 3) {
                $trail[] = (string) $response->status();
                $this->homePath = $path;

                return $response;
            }

            $trail[] = $response->status().' '.$next;
            $path = $next;
        }
    }

    /** The path a response redirects to when that stays on the host, otherwise null. */
    private function hostRedirectPath(Response $response): ?string
    {
        if (! in_array($response->status(), [301, 302, 303, 307, 308], true)) {
            return null;
        }

        $location = $response->toPsrResponse()->getHeaderLine('Location');
        $host = parse_url($location, PHP_URL_HOST);

        if ($location === '' || ($host !== null && $host !== false && strcasecmp($host, $this->host) !== 0)) {
            return null;
        }

        return $this->ownPath($location);
    }

    /**
     * An address that sends everyone to another host is not the site: what is
     * served there is what the redirect leads to, and judging the redirect
     * itself (no assets, no front controller) would only invent findings.
     */
    private function redirectsAway(Response $home): bool
    {
        $location = $home->toPsrResponse()->getHeaderLine('Location');

        if (! in_array($home->status(), [301, 302, 303, 307, 308], true) || $location === '' || $this->hostRedirectPath($home) !== null) {
            return false;
        }

        $this->add(Status::Skip, 'Further checks', "{$this->origin()}{$this->homePath} redirects to {$location} — check that address instead");

        return true;
    }

    private function checkScheme(): void
    {
        if ($this->scheme !== 'https') {
            $this->add(Status::Fail, 'Served over HTTPS', "the URL is {$this->scheme}://, a production site belongs on https://");
        }
    }

    private function checkCertificate(): void
    {
        if ($this->scheme !== 'https') {
            return;
        }

        try {
            $validUntil = $this->tls->validUntil($this->host, $this->port ?? 443, $this->timeout);
        } catch (RuntimeException $e) {
            // Carry on without verification: one run should show everything that is
            // wrong, and a bad certificate is only the first thing to be wrong.
            $this->verifyTls = false;
            $this->add(Status::Fail, 'TLS certificate', $e->getMessage());

            return;
        }

        $days = (int) floor(now()->diffInDays($validUntil, false));
        $detail = "valid until {$validUntil->toDateString()} ({$days} days)";

        $this->add(match (true) {
            $days < self::TLS_FAIL_DAYS => Status::Fail,
            $days < self::TLS_WARN_DAYS => Status::Warn,
            default => Status::Pass,
        }, 'TLS certificate', $days < self::TLS_WARN_DAYS ? "{$detail} — renewal is not happening" : $detail);
    }

    private function checkHttpRedirect(): void
    {
        // The plain-HTTP port of a site on an odd HTTPS port is anyone's guess.
        if ($this->scheme !== 'https' || $this->port !== null) {
            return;
        }

        try {
            $response = $this->request('http://'.$this->host.'/');
        } catch (ConnectionException $e) {
            $this->add(Status::Warn, 'HTTP redirects to HTTPS', 'http:// does not answer — a visitor who types it gets nothing');

            return;
        }

        $status = $response->status();
        $location = $response->toPsrResponse()->getHeaderLine('Location');

        if (in_array($status, [301, 302, 303, 307, 308], true) && str_starts_with(strtolower($location), 'https://')) {
            $this->add(Status::Pass, 'HTTP redirects to HTTPS', "{$status} → {$location}");
        } elseif ($status >= 200 && $status < 300) {
            $this->add(Status::Fail, 'HTTP redirects to HTTPS', "http:// serves the site (HTTP {$status}) instead of redirecting");
        } else {
            $this->add(Status::Warn, 'HTTP redirects to HTTPS', "http:// answers {$status} instead of redirecting");
        }
    }

    private function checkHeaders(Response $home): void
    {
        $psr = $home->toPsrResponse();

        if ($this->scheme === 'https') {
            $hsts = $psr->getHeaderLine('Strict-Transport-Security');
            preg_match('/max-age=(\d+)/i', $hsts, $maxAge);

            $this->add(
                $hsts === '' || (int) ($maxAge[1] ?? 0) < self::HSTS_MIN_SECONDS ? Status::Warn : Status::Pass,
                'HSTS',
                $hsts === '' ? 'no Strict-Transport-Security header' : $hsts,
            );
        }

        $server = $psr->getHeaderLine('Server');
        $poweredBy = $psr->getHeaderLine('X-Powered-By');

        $disclosed = array_filter([
            preg_match('/\d+\.\d+/', $server) ? "Server: {$server}" : null,
            preg_match('/PHP\/\d/i', $poweredBy) ? "X-Powered-By: {$poweredBy}" : null,
        ]);

        $this->add(
            $disclosed === [] ? Status::Pass : Status::Warn,
            'Versions hidden',
            $disclosed === [] ? '' : implode('; ', $disclosed).' — server_tokens / expose_php',
        );

        $encoding = $psr->getHeaderLine('Content-Encoding');

        $this->add(
            $encoding === '' ? Status::Warn : Status::Pass,
            'Compression',
            $encoding === '' ? 'the page comes uncompressed although gzip and br were offered' : $encoding,
        );

        $missing = array_filter([
            preg_match('/\bnosniff\b/i', $psr->getHeaderLine('X-Content-Type-Options')) ? null : 'X-Content-Type-Options: nosniff',
            $psr->getHeaderLine('X-Frame-Options') !== '' || preg_match('/frame-ancestors/i', $psr->getHeaderLine('Content-Security-Policy'))
                ? null
                : 'X-Frame-Options or a frame-ancestors policy',
        ]);

        $this->add(
            $missing === [] ? Status::Pass : Status::Warn,
            'Security headers',
            $missing === [] ? '' : 'missing: '.implode('; ', $missing),
        );
    }

    /**
     * Whether the cookies the site sets carry the flags a production site needs.
     * Laravel marks a cookie Secure only when it believes the request came over
     * HTTPS — behind a proxy it does not trust, it does not, and nothing else
     * shows it. HttpOnly is asked of the session cookies only: the XSRF cookie is
     * meant to be read by JavaScript, and cookies of a consent banner or a host's
     * bot protection are not the app's to flag.
     */
    private function checkCookies(): void
    {
        if ($this->scheme !== 'https') {
            return;
        }

        $cookies = $this->homeCookies;
        $problems = [];

        foreach ($cookies as $cookie) {
            $name = trim(strstr($cookie, '=', true) ?: $cookie);

            if (! preg_match('/;\s*secure\b/i', $cookie)) {
                $problems[] = "{$name} has no Secure flag";
            }

            if (preg_match('/session|^remember_/i', $name) && ! preg_match('/;\s*httponly\b/i', $cookie)) {
                $problems[] = "{$name} has no HttpOnly flag";
            }
        }

        $this->add(
            $problems === [] ? Status::Pass : Status::Warn,
            'Cookies',
            $problems === []
                ? ($cookies === [] ? 'none set on /' : count($cookies).' set, all Secure')
                : implode('; ', $problems).' — for the app\'s cookies: SESSION_SECURE_COOKIE, or the proxy is not trusted',
        );
    }

    /**
     * A bare domain and its www twin should not both serve the site: search engines
     * see two sites, and cookies and sessions split between them. The twin has to
     * send visitors on to the host the site is checked under, or not exist.
     *
     * Only for a bare domain or a www host. A subdomain (three or more labels)
     * has no twin anyone types, and telling a registrable domain such as
     * example.co.uk from a subdomain would need the public-suffix list.
     */
    private function checkCanonicalHost(): void
    {
        $isWww = str_starts_with($this->host, 'www.');

        if ($this->scheme !== 'https' || $this->port !== null || filter_var($this->host, FILTER_VALIDATE_IP)
            || (! $isWww && substr_count($this->host, '.') !== 1)) {
            return;
        }

        $twin = $isWww ? substr($this->host, 4) : 'www.'.$this->host;

        try {
            $response = $this->request('https://'.$twin.'/');
        } catch (ConnectionException $e) {
            // A name that does not exist is the clean case.
            $this->add(
                str_contains($e->getMessage(), 'cURL error 6') ? Status::Pass : Status::Warn,
                'Canonical host',
                str_contains($e->getMessage(), 'cURL error 6')
                    ? "{$twin} does not exist"
                    : "{$twin} cannot be reached: ".strtok($e->getMessage(), "\n"),
            );

            return;
        }

        $status = $response->status();
        $location = $response->toPsrResponse()->getHeaderLine('Location');
        $redirectsHere = in_array($status, [301, 302, 303, 307, 308], true)
            && strcasecmp((string) parse_url($location, PHP_URL_HOST), $this->host) === 0;

        $this->add(
            $redirectsHere ? Status::Pass : Status::Warn,
            'Canonical host',
            match (true) {
                $redirectsHere => "{$twin} → {$location}",
                $status >= 200 && $status < 300 => "{$twin} serves the site as well — set the preferred domain in the hosting settings",
                default => "{$twin} answers {$status} instead of redirecting to {$this->host}",
            },
        );
    }

    /**
     * The stylesheets and scripts the home page loads from its own host: that they
     * load, with the right MIME type, compressed, and — where the file name
     * carries a hash — cached for long. Every page view otherwise downloads the
     * site's CSS and JavaScript again.
     */
    private function checkAssets(string $page): void
    {
        $assets = $this->pageAssets($page);

        if ($assets === []) {
            $this->add(Status::Skip, 'Page assets', 'the page references no stylesheet or script of its own');

            return;
        }

        $broken = [];
        $uncompressed = [];
        $uncached = [];
        $fingerprinted = 0;

        foreach ($assets as $path) {
            $response = $this->get($path, ['Accept-Encoding' => 'gzip, br'], ['decode_content' => false]);
            $psr = $response->toPsrResponse();
            $file = strtok($path, '?');

            if (! $response->successful()) {
                $broken[] = "{$file} → {$response->status()}";

                continue;
            }

            $type = strtolower($psr->getHeaderLine('Content-Type'));
            $typeFits = str_ends_with($file, '.css')
                ? str_contains($type, 'text/css')
                : (bool) preg_match('/(?:java|ecma)script/', $type);

            if (! $typeFits) {
                $broken[] = "{$file} is served as ".($type === '' ? 'no type' : $type);
            }

            $length = $psr->getHeaderLine('Content-Length');

            if ($psr->getHeaderLine('Content-Encoding') === '' && ($length === '' || (int) $length >= self::COMPRESSION_MIN_BYTES)) {
                $uncompressed[] = $file;
            }

            if (preg_match('~/(?:build|assets)/(?:.*/)?[^/]*[-.][A-Za-z0-9_-]{8}\.(?:css|m?js)$~', $file)) {
                $fingerprinted++;

                if ($this->cacheSeconds($psr) < self::ASSET_MIN_MAX_AGE) {
                    $uncached[] = $file.': '.($psr->getHeaderLine('Cache-Control') ?: 'no Cache-Control or Expires');
                }
            }
        }

        $this->add(
            $broken === [] ? Status::Pass : Status::Fail,
            'Page assets load',
            $broken === [] ? count($assets).' stylesheets and scripts' : implode('; ', array_slice($broken, 0, 3)),
        );

        $this->add(
            $uncompressed === [] ? Status::Pass : Status::Warn,
            'Asset compression',
            $uncompressed === [] ? '' : implode(', ', array_slice($uncompressed, 0, 3)).' come uncompressed — gzip/brotli for text/css and javascript',
        );

        $this->add(
            match (true) {
                $fingerprinted === 0 => Status::Skip,
                $uncached === [] => Status::Pass,
                default => Status::Warn,
            },
            'Asset caching',
            match (true) {
                $fingerprinted === 0 => 'no asset with a hash in its file name to judge',
                $uncached === [] => "{$fingerprinted} fingerprinted, cached for a week or more",
                default => implode('; ', array_slice($uncached, 0, 3)).' — a hashed file never changes, so it can be cached for a year',
            },
        );
    }

    /**
     * Whether the page links to its own host over http://. On an HTTPS page that is
     * mixed content, which browsers block for scripts and styles — and the sign
     * that the app builds its URLs from a request it believes was plain HTTP: the
     * proxy's X-Forwarded-Proto is not trusted, or APP_URL says http://.
     */
    private function checkMixedContent(string $page): void
    {
        if ($this->scheme !== 'https') {
            return;
        }

        $count = preg_match_all(
            '~\b(?:href|src|action|poster|data-src)\s*=\s*["\']?\s*http://'.preg_quote($this->host, '~').'(?::\d+)?(?=[/"\'\s?#>])~i',
            $page,
        );

        $this->add(
            $count === 0 ? Status::Pass : Status::Warn,
            'No mixed content',
            $count === 0
                ? ''
                : sprintf('%d reference%s to http://%s in the page — APP_URL, or the proxy is not trusted (X-Forwarded-Proto)', $count, $count === 1 ? '' : 's', $this->host),
        );
    }

    private function checkHiddenFiles(): void
    {
        $served = [];

        foreach (self::HIDDEN_FILES as $path => $signature) {
            $response = $this->get($path);

            if ($response->successful() && preg_match($signature, $this->peek($response))) {
                $served[] = $path;
            }
        }

        $this->add(
            $served === [] ? Status::Pass : Status::Fail,
            'Project files not served',
            $served === []
                ? count(self::HIDDEN_FILES).' paths probed'
                : implode(', ', $served).' can be read — the document root is probably the project folder, not public/',
        );
    }

    private function checkListings(): void
    {
        $listed = [];

        foreach (self::LISTING_PATHS as $path) {
            $response = $this->get($path);

            if ($response->successful() && preg_match('/<title>Index of |<h1>Index of /i', $this->peek($response))) {
                $listed[] = $path;
            }
        }

        $this->add(
            $listed === [] ? Status::Pass : Status::Fail,
            'No folder listings',
            $listed === [] ? '' : implode(', ', $listed).' list their content — switch directory indexes off',
        );
    }

    private function checkFrontController(): void
    {
        if ($this->healthPath === null || $this->healthPath === '') {
            return;
        }

        $status = $this->get($this->healthPath)->status();

        $this->add(
            $status === 200 ? Status::Pass : Status::Fail,
            "Front controller ({$this->healthPath})",
            $status === 200
                ? ''
                : "answers {$status} — URL rewriting to index.php may be broken, or the app has no such route (--health=)",
        );
    }

    private function checkPhpVersion(Response $home): void
    {
        if ($this->expectedPhp === null) {
            return;
        }

        if (! preg_match('/PHP\/(\d+\.\d+)/i', $home->toPsrResponse()->getHeaderLine('X-Powered-By'), $match)) {
            $this->add(Status::Skip, 'PHP version', "X-Powered-By is hidden, so the site's PHP cannot be compared with {$this->expectedPhp}");

            return;
        }

        $this->add(
            $match[1] === $this->expectedPhp ? Status::Pass : Status::Fail,
            'PHP version',
            $match[1] === $this->expectedPhp
                ? "PHP {$match[1]}"
                : "the site runs PHP {$match[1]}, the deploy pins {$this->expectedPhp} — set the PHP version of the hosting plan or remote_php",
        );
    }

    /**
     * The stylesheets and scripts of the page that live on its own host, as paths
     * with their query, in document order and without repeats.
     *
     * @return list<string>
     */
    private function pageAssets(string $page): array
    {
        preg_match_all('/<(link|script)\b[^>]*>/i', $page, $tags, PREG_SET_ORDER);

        $paths = [];

        foreach ($tags as [$tag, $name]) {
            $attribute = strtolower($name) === 'script' ? 'src' : 'href';

            if ($attribute === 'href' && ! preg_match('/\brel\s*=\s*["\']?[^"\'>]*\bstylesheet\b/i', $tag)) {
                continue;
            }

            if (! preg_match('/\b'.$attribute.'\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $match)) {
                continue;
            }

            $path = $this->ownPath(html_entity_decode($match[1] !== '' ? $match[1] : ($match[2] ?? '')));

            if ($path !== null && preg_match('~\.(?:css|m?js)$~i', (string) strtok($path, '?'))) {
                $paths[$path] = true;
            }
        }

        return array_slice(array_keys($paths), 0, self::ASSET_LIMIT);
    }

    /** Path and query of a URL on the site's own host; null for any other host or scheme. */
    private function ownPath(string $url): ?string
    {
        $parts = parse_url($url);

        if ($parts === false || (isset($parts['host']) ? strcasecmp($parts['host'], $this->host) !== 0 : isset($parts['scheme']))) {
            return null;
        }

        $path = $parts['path'] ?? '';

        if ($path === '') {
            return null;
        }

        return ($path[0] === '/' ? $path : '/'.$path).(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    /** How long a response may be reused without asking again, in seconds. */
    private function cacheSeconds(ResponseInterface $response): int
    {
        $control = strtolower($response->getHeaderLine('Cache-Control'));

        if (preg_match('/no-store|no-cache/', $control)) {
            return 0;
        }

        if (preg_match('/max-age=(\d+)/', $control, $maxAge)) {
            return (int) $maxAge[1];
        }

        $expires = strtotime($response->getHeaderLine('Expires'));

        return $expires === false ? 0 : max(0, $expires - time());
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $options
     */
    private function get(string $path, array $headers = [], array $options = []): Response
    {
        return $this->request($this->origin().$path, $headers, $options);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $options
     */
    private function request(string $url, array $headers = [], array $options = []): Response
    {
        return $this->client($headers, $options)->get($url);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $options
     */
    private function client(array $headers, array $options): PendingRequest
    {
        return Http::withoutRedirecting()
            ->withUserAgent('mmoollllee/laravel-deployer webserver check')
            ->withHeaders($headers)
            ->timeout($this->timeout)
            // Streamed, so a file that turns out to be served is read from its
            // first bytes and the connection dropped, not downloaded.
            ->withOptions(['stream' => true, 'verify' => $this->verifyTls] + $options);
    }

    private function origin(): string
    {
        return $this->scheme.'://'.$this->host.($this->port === null ? '' : ':'.$this->port);
    }

    /** The start of the body, then the connection is let go. */
    private function peek(Response $response, int $limit = self::PEEK_BYTES): string
    {
        $body = $response->toPsrResponse()->getBody();
        $peek = '';

        try {
            while (! $body->eof() && strlen($peek) < $limit) {
                $peek .= $body->read($limit - strlen($peek));
            }
        } finally {
            $body->close();
        }

        return $peek;
    }

    private function add(Status $status, string $label, string $detail = ''): void
    {
        $this->findings[] = new Finding($status, $label, $detail);
    }
}

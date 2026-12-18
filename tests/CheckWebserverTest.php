<?php

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Mmoollllee\LaravelDeployer\Webserver\TlsCertificate;

/*
 * The checks run over HTTP, so the tests fake the HTTP client and put a stand-in
 * where the TLS handshake would be. `fakeSite()` is a site as it should be;
 * every test overrides the one thing it is about.
 */

/**
 * The headers of a home page that has nothing to complain about. An override of
 * null takes a header away.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function homeHeaders(array $overrides = []): array
{
    return array_filter($overrides + [
        'Content-Type' => 'text/html',
        'Content-Encoding' => 'br',
        'Server' => 'nginx',
        'Strict-Transport-Security' => 'max-age=31536000',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
    ], fn ($value) => $value !== null);
}

/**
 * A home page as a stub: a closure, so every request gets a response — and a body —
 * of its own, as it would from a server. The check closes each body after reading it.
 *
 * @param  array<string, mixed>  $headers
 */
function homePage(string $html = '<html>home</html>', array $headers = []): Closure
{
    return fn () => Http::response($html, 200, homeHeaders($headers));
}

/**
 * @param  array<string, mixed>  $responses  URL → Http::response(), tried before the healthy defaults
 */
function fakeSite(array $responses = [], string $host = 'example.test'): void
{
    $twin = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.'.$host;

    $healthy = [
        "https://{$host}/" => homePage(),
        "https://{$host}/up" => Http::response('', 200),
        "http://{$host}/" => Http::response('', 301, ['Location' => "https://{$host}/"]),
        "https://{$twin}/" => Http::response('', 301, ['Location' => "https://{$host}/"]),
    ];

    // Http::fake() uses the first stub that matches: overrides first, the 404 for
    // every other path last.
    Http::fake($responses + $healthy + ['*' => Http::response('Not found', 404)]);
}

beforeEach(function () {
    $this->tls = $this->mock(TlsCertificate::class);
    $this->tls->shouldReceive('validUntil')
        ->andReturnUsing(fn () => CarbonImmutable::now()->addDays(60))
        ->byDefault();
});

it('passes a site that is set up as it should be', function () {
    fakeSite();

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('Everything checked is in order.')
        ->assertSuccessful();
});

it('falls back to APP_URL without an argument', function () {
    config(['app.url' => 'https://example.test']);
    fakeSite();

    $this->artisan('app:check-webserver')->assertSuccessful();

    Http::assertSent(fn ($request) => $request->url() === 'https://example.test/up');
});

it('refuses a value that is not a URL', function () {
    $this->artisan('app:check-webserver', ['urls' => ['example.test']])
        ->expectsOutputToContain('Not a usable URL')
        ->assertFailed();
});

/*
 * The one that matters most: a document root on the project folder.
 */
it('fails when the project files are served and does not repeat their content', function () {
    fakeSite([
        'https://example.test/.env' => Http::response("APP_KEY=base64:c2VjcmV0\nDB_PASSWORD=hunter2\n", 200, ['Content-Type' => 'text/plain']),
        'https://example.test/.git/config' => Http::response("[core]\n\trepositoryformatversion = 0\n", 200),
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('/.env, /.git/config can be read')
        ->doesntExpectOutputToContain('hunter2')
        ->doesntExpectOutputToContain('c2VjcmV0')
        ->assertFailed();
});

it('does not take a catch-all page for a leaked file', function () {
    // A CMS answers 200 to any path; that page contains none of the files' own
    // content. A closure, so every request gets a response — and a body — of its
    // own, as it would from a server: the check closes each body after reading it.
    fakeSite(['https://example.test/*' => fn () => Http::response('<html><h1>Welcome</h1></html>', 200, ['Content-Type' => 'text/html'])]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('Project files not served')
        ->assertSuccessful();
});

it('fails on a folder listing', function () {
    fakeSite([
        'https://example.test/storage/' => Http::response('<html><head><title>Index of /storage</title></head>', 200),
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('/storage/ list their content')
        ->assertFailed();
});

it('fails when plain HTTP serves the site instead of redirecting', function () {
    fakeSite(['http://example.test/' => Http::response('<html>home</html>', 200)]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('http:// serves the site (HTTP 200)')
        ->assertFailed();
});

it('warns, without failing, when http:// does not answer at all', function () {
    fakeSite(['http://example.test/' => fn () => throw new ConnectionException('Connection refused')]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('http:// does not answer')
        ->assertSuccessful();
});

it('fails when the front controller route does not answer', function () {
    fakeSite(['https://example.test/up' => Http::response('Not found', 404)]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('answers 404')
        ->assertFailed();
});

it('skips the front controller check for an empty --health', function () {
    fakeSite(['https://example.test/up' => Http::response('Not found', 404)]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test'], '--health' => ''])
        ->assertSuccessful();

    Http::assertNotSent(fn ($request) => $request->url() === 'https://example.test/up');
});

it('fails an http:// URL, since production belongs on https', function () {
    fakeSite(['http://example.test/' => Http::response('<html>home</html>', 200)]);

    $this->artisan('app:check-webserver', ['urls' => ['http://example.test']])
        ->expectsOutputToContain('a production site belongs on https://')
        ->assertFailed();
});

/*
 * Certificate: the verdict follows the days left, and a broken certificate does
 * not stop the rest of the run.
 */
it('fails a certificate that is about to lapse', function () {
    $this->tls->shouldReceive('validUntil')->andReturn(CarbonImmutable::now()->addDays(3));
    fakeSite();

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('renewal is not happening')
        ->assertFailed();
});

it('warns about a certificate that should have been renewed by now', function () {
    $this->tls->shouldReceive('validUntil')->andReturn(CarbonImmutable::now()->addDays(15));
    fakeSite();

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('renewal is not happening')
        ->assertSuccessful();
});

it('reports a certificate that cannot be verified and keeps checking', function () {
    $this->tls->shouldReceive('validUntil')->andThrow(new RuntimeException('certificate verify failed'));

    $verified = [];
    fakeSite([
        'https://example.test/.env' => Http::response('APP_KEY=base64:c2VjcmV0', 200),
        // The options the client was configured with reach the stub.
        'https://example.test/up' => function ($request, array $options) use (&$verified) {
            $verified[] = $options['verify'];

            return Http::response('', 200);
        },
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('certificate verify failed')
        // The rest of the run still happened ...
        ->expectsOutputToContain('/.env can be read')
        ->assertFailed();

    // ... and without verification, which the certificate has just failed.
    expect($verified)->toBe([false]);
});

it('verifies the certificate on every request while it is fine', function () {
    $verified = [];
    fakeSite([
        'https://example.test/up' => function ($request, array $options) use (&$verified) {
            $verified[] = $options['verify'];

            return Http::response('', 200);
        },
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])->assertSuccessful();

    expect($verified)->toBe([true]);
});

/*
 * Warnings: worth knowing, not a reason to fail a deploy.
 */
it('warns about missing HSTS, disclosed versions and missing compression', function () {
    fakeSite([
        'https://example.test/' => homePage(headers: [
            'Content-Encoding' => null,
            'Strict-Transport-Security' => null,
            'Server' => 'nginx/1.24.0',
            'X-Powered-By' => 'PHP/8.4.29',
        ]),
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('no Strict-Transport-Security header')
        ->expectsOutputToContain('Server: nginx/1.24.0; X-Powered-By: PHP/8.4.29')
        ->expectsOutputToContain('the page comes uncompressed')
        ->expectsOutputToContain('3 warnings.')
        ->assertSuccessful();
});

it('fails on warnings with --strict', function () {
    fakeSite([
        'https://example.test/' => homePage(headers: ['Strict-Transport-Security' => null]),
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test'], '--strict' => true])
        ->expectsOutputToContain('1 warning.')
        ->assertFailed();
});

/*
 * PHP version: the CLI the deploy pins against the PHP the site announces.
 */
it('fails when the site runs another PHP than the deploy pins', function () {
    fakeSite([
        'https://example.test/' => homePage(headers: ['X-Powered-By' => 'PHP/8.3.12']),
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test'], '--php' => '8.4'])
        ->expectsOutputToContain('the site runs PHP 8.3, the deploy pins 8.4')
        ->assertFailed();
});

it('accepts a site on the PHP the deploy pins', function () {
    fakeSite([
        'https://example.test/' => homePage(headers: ['X-Powered-By' => 'PHP/8.4.29']),
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test'], '--php' => '8.4'])
        ->expectsOutputToContain('PHP 8.4')
        ->assertSuccessful();
});

it('does not guess when X-Powered-By is hidden', function () {
    fakeSite();

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test'], '--php' => '8.4'])
        ->expectsOutputToContain('X-Powered-By is hidden')
        ->assertSuccessful();
});

it('reports a host that cannot be reached', function () {
    Http::fake(['*' => fn () => throw new ConnectionException('cURL error 6: Could not resolve host: example.test')]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('Could not resolve host')
        ->assertFailed();
});

it('checks every URL and fails if one of them does', function () {
    fakeSite([
        'https://other.test/' => Http::response('<html>home</html>', 200),
        'https://other.test/.env' => Http::response('APP_KEY=base64:c2VjcmV0', 200),
        'http://other.test/' => Http::response('', 301, ['Location' => 'https://other.test/']),
        'https://other.test/up' => Http::response('', 200),
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test', 'https://other.test']])
        ->expectsOutputToContain('https://example.test')
        ->expectsOutputToContain('https://other.test')
        ->expectsOutputToContain('/.env can be read')
        ->assertFailed();
});

/*
 * The page's own assets: that they load, the MIME type, compression and — for a
 * file whose name carries a hash — a cache that lasts.
 */
const PAGE_WITH_ASSETS = '<html><head>'
    .'<link rel="stylesheet" href="/build/assets/app-Bvzvr0Bf.css">'
    .'<script type="module" src="https://example.test/build/assets/app-CxCBfzsO.js"></script>'
    .'</head></html>';

/**
 * @param  array<string, mixed>  $headers
 */
function assetResponse(string $type, array $headers = []): Closure
{
    return fn () => Http::response('body', 200, array_filter($headers + [
        'Content-Type' => $type,
        'Content-Encoding' => 'br',
        'Cache-Control' => 'public, max-age=31536000, immutable',
    ], fn ($value) => $value !== null));
}

it('passes a page whose assets load compressed and cached for a year', function () {
    fakeSite([
        'https://example.test/' => homePage(PAGE_WITH_ASSETS),
        'https://example.test/build/assets/app-Bvzvr0Bf.css' => assetResponse('text/css'),
        'https://example.test/build/assets/app-CxCBfzsO.js' => assetResponse('text/javascript'),
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('2 stylesheets and scripts')
        ->expectsOutputToContain('Everything checked is in order.')
        ->assertSuccessful();
});

it('warns about assets that come uncompressed and without a cache', function () {
    fakeSite([
        'https://example.test/' => homePage(PAGE_WITH_ASSETS),
        'https://example.test/build/assets/app-Bvzvr0Bf.css' => assetResponse('text/css', ['Content-Encoding' => null, 'Cache-Control' => null]),
        'https://example.test/build/assets/app-CxCBfzsO.js' => assetResponse('text/javascript'),
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('/build/assets/app-Bvzvr0Bf.css come uncompressed')
        ->expectsOutputToContain('/build/assets/app-Bvzvr0Bf.css: no Cache-Control or Expires')
        ->expectsOutputToContain('2 warnings.')
        ->assertSuccessful();
});

it('warns about a short cache on a fingerprinted asset', function () {
    fakeSite([
        'https://example.test/' => homePage(PAGE_WITH_ASSETS),
        'https://example.test/build/assets/app-Bvzvr0Bf.css' => assetResponse('text/css', ['Cache-Control' => 'public, max-age=60']),
        'https://example.test/build/assets/app-CxCBfzsO.js' => assetResponse('text/javascript'),
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('app-Bvzvr0Bf.css: public, max-age=60')
        ->expectsOutputToContain('1 warning.')
        ->assertSuccessful();
});

it('does not ask a long cache of an asset without a hash in its name', function () {
    fakeSite([
        'https://example.test/' => homePage('<script src="/js/app.js"></script>'),
        'https://example.test/js/app.js' => assetResponse('text/javascript', ['Cache-Control' => null]),
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('no asset with a hash in its file name to judge')
        ->expectsOutputToContain('Everything checked is in order.')
        ->assertSuccessful();
});

it('fails when an asset of the page does not load', function () {
    fakeSite([
        'https://example.test/' => homePage(PAGE_WITH_ASSETS),
        'https://example.test/build/assets/app-Bvzvr0Bf.css' => Http::response('Not found', 404),
        'https://example.test/build/assets/app-CxCBfzsO.js' => assetResponse('text/javascript'),
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('/build/assets/app-Bvzvr0Bf.css → 404')
        ->assertFailed();
});

it('fails when a stylesheet is served with the wrong MIME type', function () {
    fakeSite([
        'https://example.test/' => homePage(PAGE_WITH_ASSETS),
        'https://example.test/build/assets/app-Bvzvr0Bf.css' => assetResponse('text/html'),
        'https://example.test/build/assets/app-CxCBfzsO.js' => assetResponse('text/javascript'),
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('/build/assets/app-Bvzvr0Bf.css is served as text/html')
        ->assertFailed();
});

it('leaves the assets of other hosts alone', function () {
    fakeSite(['https://example.test/' => homePage('<script src="https://cdn.other.test/lib.js"></script>')]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('the page references no stylesheet or script of its own')
        ->assertSuccessful();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'cdn.other.test'));
});

/*
 * Behind a proxy the app does not trust, it builds http:// URLs and cookies
 * without Secure.
 */
it('warns about links to the own host over http://', function () {
    fakeSite(['https://example.test/' => homePage('<a href="http://example.test/kontakt">Kontakt</a><a href=\'http://example.test:80/x\'>x</a>')]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('2 references to http://example.test in the page')
        ->expectsOutputToContain('1 warning.')
        ->assertSuccessful();
});

it('does not mind http:// links to other sites', function () {
    fakeSite(['https://example.test/' => homePage('<a href="http://other.test/">other</a><a href="http://example.test.evil.test/">x</a>')]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('Everything checked is in order.')
        ->assertSuccessful();
});

it('warns about cookies without Secure, and a session cookie without HttpOnly', function () {
    fakeSite(['https://example.test/' => homePage(headers: [
        'Set-Cookie' => ['app_session=abc; path=/; samesite=lax', 'XSRF-TOKEN=def; path=/'],
    ])]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('app_session has no Secure flag; app_session has no HttpOnly flag; XSRF-TOKEN has no Secure flag')
        ->doesntExpectOutputToContain('XSRF-TOKEN has no HttpOnly')
        ->expectsOutputToContain('1 warning.')
        ->assertSuccessful();
});

it('asks HttpOnly of session cookies only', function () {
    fakeSite(['https://example.test/' => homePage(headers: [
        'Set-Cookie' => ['consent=1; path=/; secure', 'sec-fetch-unsupported=1; path=/; secure'],
    ])]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('2 set, all Secure')
        ->assertSuccessful();
});

it('passes cookies that are Secure, and HttpOnly where they should be', function () {
    fakeSite(['https://example.test/' => homePage(headers: [
        'Set-Cookie' => ['app_session=abc; path=/; secure; httponly; samesite=lax', 'XSRF-TOKEN=def; path=/; secure'],
    ])]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('2 set, all Secure')
        ->expectsOutputToContain('Everything checked is in order.')
        ->assertSuccessful();
});

/*
 * Security headers and the www twin of a bare domain.
 */
it('warns about missing security headers', function () {
    fakeSite(['https://example.test/' => homePage(headers: ['X-Content-Type-Options' => null, 'X-Frame-Options' => null])]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('missing: X-Content-Type-Options: nosniff; X-Frame-Options or a frame-ancestors policy')
        ->expectsOutputToContain('1 warning.')
        ->assertSuccessful();
});

it('takes a frame-ancestors policy for frame protection', function () {
    fakeSite(['https://example.test/' => homePage(headers: [
        'X-Frame-Options' => null,
        'Content-Security-Policy' => "default-src 'self'; frame-ancestors 'self'",
    ])]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('Everything checked is in order.')
        ->assertSuccessful();
});

it('warns when the www twin serves the site as well', function () {
    fakeSite(['https://www.example.test/' => Http::response('<html>home</html>', 200)]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('www.example.test serves the site as well')
        ->expectsOutputToContain('1 warning.')
        ->assertSuccessful();
});

it('does not mind a www twin that does not exist', function () {
    fakeSite(['https://www.example.test/' => fn () => throw new ConnectionException('cURL error 6: Could not resolve host: www.example.test')]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('www.example.test does not exist')
        ->expectsOutputToContain('Everything checked is in order.')
        ->assertSuccessful();
});

it('looks for the bare twin of a www host', function () {
    fakeSite(['https://example.test/' => Http::response('<html>home</html>', 200)], host: 'www.example.test');

    $this->artisan('app:check-webserver', ['urls' => ['https://www.example.test']])
        ->expectsOutputToContain('example.test serves the site as well')
        ->expectsOutputToContain('1 warning.')
        ->assertSuccessful();
});

it('leaves a subdomain without a twin check', function () {
    fakeSite(host: 'jobs.example.test');

    $this->artisan('app:check-webserver', ['urls' => ['https://jobs.example.test']])
        ->doesntExpectOutputToContain('Canonical host')
        ->assertSuccessful();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'www.jobs.example.test'));
});

/*
 * Redirects of the home page: one that stays on the host is followed to the page,
 * one that leaves the host is not judged.
 */
it('reads the page behind a redirect on the host itself', function () {
    fakeSite([
        'https://example.test/' => fn () => Http::response('', 302, ['Location' => '/de/', 'Set-Cookie' => 'lang=de; path=/']),
        'https://example.test/de/' => homePage(PAGE_WITH_ASSETS),
        'https://example.test/build/assets/app-Bvzvr0Bf.css' => assetResponse('text/css'),
        'https://example.test/build/assets/app-CxCBfzsO.js' => assetResponse('text/javascript'),
    ]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('GET / → 302 /de/ → 200')
        ->expectsOutputToContain('2 stylesheets and scripts')
        // The cookie of the redirect counts as well.
        ->expectsOutputToContain('lang has no Secure flag')
        ->assertSuccessful();
});

it('does not judge an address that redirects to another host', function () {
    fakeSite(['https://example.test/' => fn () => Http::response('', 301, ['Location' => 'https://www.example.test/'])]);

    $this->artisan('app:check-webserver', ['urls' => ['https://example.test']])
        ->expectsOutputToContain('redirects to https://www.example.test/ — check that address instead')
        ->expectsOutputToContain('Everything checked is in order.')
        ->assertSuccessful();

    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/up'));
});

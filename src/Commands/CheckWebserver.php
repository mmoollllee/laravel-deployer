<?php

namespace Mmoollllee\LaravelDeployer\Commands;

use Illuminate\Console\Command;
use Mmoollllee\LaravelDeployer\Webserver\Finding;
use Mmoollllee\LaravelDeployer\Webserver\Status;
use Mmoollllee\LaravelDeployer\Webserver\TlsCertificate;
use Mmoollllee\LaravelDeployer\Webserver\WebserverCheck;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Checks what the web server in front of a site actually serves: document root,
 * HTTPS, certificate, front controller and a few headers. See {@see WebserverCheck}
 * for what is looked at and why it is done over HTTP.
 *
 * Runs from anywhere that can reach the site — the developer machine against
 * production is the point of it: `dep webserver:check` hands it the URL from the
 * server's .env. On the server itself it would mostly check the loopback route.
 */
class CheckWebserver extends Command
{
    // Declared as properties rather than #[Signature]/#[Description]: those
    // attributes are Laravel 13, and this package supports 12 as well.
    protected $signature = 'app:check-webserver
        {urls?* : Sites to check, e.g. https://example.com (default: APP_URL)}
        {--php= : PHP "major.minor" the site is meant to run on, e.g. 8.4}
        {--health=/up : A route the app answers with 200; empty skips the front-controller check}
        {--timeout=10 : Seconds to wait for each request}
        {--strict : Fail on warnings too}';

    protected $description = 'Checks the production web server (Apache/Nginx) from outside: document root, HTTPS, TLS, front controller';

    public function handle(TlsCertificate $tls): int
    {
        $urls = $this->argument('urls') ?: array_filter([(string) config('app.url')]);

        if ($urls === []) {
            $this->components->error('No URL: pass one as argument or set APP_URL.');

            return self::FAILURE;
        }

        $failures = 0;
        $warnings = 0;

        foreach ($urls as $url) {
            try {
                $check = new WebserverCheck(
                    $url,
                    $tls,
                    timeout: max(1, (int) $this->option('timeout')),
                    expectedPhp: $this->option('php') ?: null,
                    healthPath: $this->option('health') ?: null,
                );
            } catch (RuntimeException $e) {
                $this->components->error($e->getMessage());

                return self::FAILURE;
            }

            $this->newLine();
            $this->line("  <options=bold>{$url}</>");

            $findings = $check->run();

            foreach ($findings as $finding) {
                $this->line($this->render($finding));
            }

            $failures += count(array_filter($findings, fn (Finding $f) => $f->status === Status::Fail));
            $warnings += count(array_filter($findings, fn (Finding $f) => $f->status === Status::Warn));
        }

        $this->newLine();

        if ($failures > 0) {
            $this->components->error(sprintf('%d failed, %d warning%s.', $failures, $warnings, $warnings === 1 ? '' : 's'));

            return self::FAILURE;
        }

        if ($warnings > 0) {
            $this->components->warn(sprintf('%d warning%s.', $warnings, $warnings === 1 ? '' : 's'));

            return $this->option('strict') ? self::FAILURE : self::SUCCESS;
        }

        $this->components->info('Everything checked is in order.');

        return self::SUCCESS;
    }

    private function render(Finding $finding): string
    {
        [$mark, $color] = match ($finding->status) {
            Status::Pass => ['✓', 'green'],
            Status::Warn => ['!', 'yellow'],
            Status::Fail => ['✗', 'red'],
            Status::Skip => ['-', 'gray'],
        };

        // The detail can carry what the server sent back (a header, an error
        // message): escaped, so it cannot be read as a style tag.
        $detail = $finding->detail === '' ? '' : ' <fg=gray>— '.OutputFormatter::escape($finding->detail).'</>';

        return sprintf('  <fg=%s>%s</> %s%s', $color, $mark, OutputFormatter::escape($finding->label), $detail);
    }
}

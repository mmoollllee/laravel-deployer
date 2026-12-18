<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/*
 * `dep webserver:check` for real: Deployer against localhost. The check itself is
 * tested in CheckWebserverTest; here `artisan` is a stand-in that writes down
 * what it was called with (and exits with the code the test asks for), so the
 * task is held to its own job — which URLs it passes on, with which options.
 */

beforeEach(function () {
    $this->sandbox = sys_get_temp_dir().'/laravel-deployer-'.bin2hex(random_bytes(4));

    File::ensureDirectoryExists($this->sandbox.'/remote');
    File::ensureDirectoryExists($this->sandbox.'/local');
    File::ensureDirectoryExists($this->sandbox.'/home');

    File::put($this->sandbox.'/local/artisan', <<<'PHP'
        <?php
        file_put_contents(__DIR__.'/arguments', implode("\n", array_slice($argv, 1)));
        exit((int) getenv('CHECK_EXIT_CODE'));
        PHP);

    // $extra is configuration the test adds to the host's deploy.php.
    $this->deployFile = fn (string $extra = '') => File::put($this->sandbox.'/local/deploy.php', sprintf(<<<'PHP'
        <?php

        namespace Deployer;

        require_once %s;

        localhost()->set('deploy_path', %s);
        %s
        PHP,
        var_export(dirname(__DIR__).'/recipe/app.php', true),
        var_export($this->sandbox.'/remote', true),
        $extra,
    ));

    ($this->deployFile)();

    $this->dep = fn (array $env = []) => tap(new Process(
        [dirname(__DIR__).'/vendor/bin/dep', 'webserver:check', '--file='.$this->sandbox.'/local/deploy.php', '--no-interaction'],
        $this->sandbox,
        ['HOME' => $this->sandbox.'/home', 'DO_NOT_SHOW_BANNER' => 'true'] + $env,
    ))->run();

    $this->arguments = fn () => file($this->sandbox.'/local/arguments', FILE_IGNORE_NEW_LINES);
});

afterEach(function () {
    File::deleteDirectory($this->sandbox);
});

it('checks the APP_URL of the remote .env, with the PHP the deploy pins', function () {
    File::put($this->sandbox.'/remote/.env', "APP_NAME=Site\nAPP_URL=https://example.test\n");

    $dep = ($this->dep)();

    expect($dep->getExitCode())->toBe(0, $dep->getOutput().$dep->getErrorOutput())
        ->and(($this->arguments)())->toBe([
            'app:check-webserver',
            'https://example.test',
            '--health=/up',
            '--php='.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
        ]);
});

it('reads an APP_URL that is quoted in the .env', function () {
    File::put($this->sandbox.'/remote/.env', "APP_URL=\"https://example.test\"\n");

    $dep = ($this->dep)();

    expect($dep->getExitCode())->toBe(0, $dep->getOutput().$dep->getErrorOutput())
        ->and(($this->arguments)()[1])->toBe('https://example.test');
});

it('checks the configured sites instead, and passes the health route on', function () {
    File::put($this->sandbox.'/remote/.env', "APP_URL=https://example.test\n");
    ($this->deployFile)("set('webserver_check_urls', ['https://example.test', 'https://jobs.example.test']); set('webserver_check_health', '');");

    $dep = ($this->dep)();

    expect($dep->getExitCode())->toBe(0, $dep->getOutput().$dep->getErrorOutput())
        ->and(array_slice(($this->arguments)(), 1, 3))->toBe([
            'https://example.test',
            'https://jobs.example.test',
            '--health=',
        ]);
});

it('fails the task when the check fails', function () {
    File::put($this->sandbox.'/remote/.env', "APP_URL=https://example.test\n");

    $dep = ($this->dep)(['CHECK_EXIT_CODE' => '1']);

    expect($dep->getExitCode())->not->toBe(0);
});

it('has nothing to check without a URL, and says so', function () {
    $dep = ($this->dep)();

    expect($dep->getExitCode())->toBe(0, $dep->getOutput().$dep->getErrorOutput())
        ->and($dep->getOutput().$dep->getErrorOutput())->toContain('No URL to check')
        ->and($this->sandbox.'/local/arguments')->not->toBeFile();
});

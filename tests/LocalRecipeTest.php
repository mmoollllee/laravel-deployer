<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/*
 * The local recipe runs for real here: Deployer against localhost, through the
 * entry recipes a site requires, with HOME pointing into a sandbox.
 */

beforeEach(function () {
    $this->sandbox = sys_get_temp_dir().'/laravel-deployer-'.bin2hex(random_bytes(4));
    $this->log = $this->sandbox.'/calls.log';
    $this->localRecipe = $this->sandbox.'/home/.config/laravel-deployer/local.php';

    File::ensureDirectoryExists(dirname($this->localRecipe));

    // The site replaces `deploy` after the entry recipe, as many sites do.
    $this->site = function (string $recipe): void {
        File::put($this->sandbox.'/deploy.php', sprintf(<<<'PHP'
            <?php

            namespace Deployer;

            require %s;

            localhost()->set('deploy_path', %s);

            task('deploy', fn () => file_put_contents(%s, "site deploy\n", FILE_APPEND));
            PHP,
            var_export(dirname(__DIR__).'/recipe/'.$recipe, true),
            var_export($this->sandbox, true),
            var_export($this->log, true),
        ));
    };

    $this->dep = function (string ...$arguments): Process {
        $dep = new Process(
            [dirname(__DIR__).'/vendor/bin/dep', ...$arguments, '--file='.$this->sandbox.'/deploy.php', '--no-interaction'],
            $this->sandbox,
            ['HOME' => $this->sandbox.'/home'],
        );
        $dep->run();

        return $dep;
    };
});

afterEach(function () {
    File::deleteDirectory($this->sandbox);
});

it('runs a hook of the local recipe after the deploy task a site defines itself', function (string $recipe) {
    ($this->site)($recipe);
    File::put($this->localRecipe, sprintf(<<<'PHP'
        <?php

        namespace Deployer;

        task('local:report', fn () => file_put_contents(%s, "local report\n", FILE_APPEND));
        after('deploy', 'local:report');
        PHP, var_export($this->log, true)));

    $dep = ($this->dep)('deploy');

    expect($dep->getExitCode())->toBe(0, $dep->getOutput().$dep->getErrorOutput())
        ->and(file($this->log, FILE_IGNORE_NEW_LINES))->toBe(['site deploy', 'local report']);
})->with(['app.php', 'signatur.php']);

it('lets the local recipe override a default of the entry recipe', function () {
    ($this->site)('signatur.php');
    File::put($this->localRecipe, "<?php\n\nnamespace Deployer;\n\nset('files_pull_delete', 'local');\n");
    File::append($this->sandbox.'/deploy.php', sprintf(
        "\ntask('show', fn () => file_put_contents(%s, get('files_pull_delete')));\n",
        var_export($this->log, true),
    ));

    ($this->dep)('show');

    expect(File::get($this->log))->toBe('local');
});

it('deploys as before without a local recipe', function (string $recipe) {
    ($this->site)($recipe);

    $dep = ($this->dep)('deploy');

    expect($dep->getExitCode())->toBe(0, $dep->getOutput().$dep->getErrorOutput())
        ->and(file($this->log, FILE_IGNORE_NEW_LINES))->toBe(['site deploy']);
})->with(['app.php', 'signatur.php']);

it('loads nothing from a folder named ~ when there is no HOME', function () {
    ($this->site)('app.php');
    $planted = $this->sandbox.'/~/.config/laravel-deployer/local.php';
    File::ensureDirectoryExists(dirname($planted));
    File::put($planted, sprintf(
        "<?php\n\nfile_put_contents(%s, \"planted\\n\", FILE_APPEND);\n",
        var_export($this->log, true),
    ));

    $dep = new Process(
        [dirname(__DIR__).'/vendor/bin/dep', 'deploy', '--file='.$this->sandbox.'/deploy.php', '--no-interaction'],
        $this->sandbox,
        ['HOME' => false],
    );
    $dep->run();

    expect($dep->getExitCode())->toBe(0, $dep->getOutput().$dep->getErrorOutput())
        ->and(file($this->log, FILE_IGNORE_NEW_LINES))->toBe(['site deploy']);
});

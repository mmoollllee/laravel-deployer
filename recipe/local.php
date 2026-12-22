<?php

/**
 * The operator's own recipe, if this machine has one:
 * ~/.config/laravel-deployer/local.php
 *
 * For tasks and hooks that belong to the machine a deploy starts from rather
 * than to a site, so no site's repository has to mention them. The entry
 * recipes load this file last: every task exists to be hooked onto, and the
 * package's defaults can be overridden. The site's deploy.php continues after
 * it and has the final say; a hook on a task the site replaces stays in place.
 */

namespace Deployer;

use function Deployer\Support\parse_home_dir;

$localRecipe = parse_home_dir('~/.config/laravel-deployer/local.php');

// Without a HOME the tilde stays, and would name a folder in the working directory.
if (! str_starts_with($localRecipe, '~') && is_file($localRecipe)) {
    require_once $localRecipe;
}

unset($localRecipe);

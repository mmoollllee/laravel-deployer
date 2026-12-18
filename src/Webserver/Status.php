<?php

namespace Mmoollllee\LaravelDeployer\Webserver;

/**
 * Outcome of one webserver check. A warning is a deviation worth knowing about
 * (no HSTS, a disclosed version); a failure is a site that is broken or exposed.
 * "Skip" means the check could not run, which is not the same as passing it.
 */
enum Status: string
{
    case Pass = 'pass';
    case Warn = 'warn';
    case Fail = 'fail';
    case Skip = 'skip';
}

<?php

namespace Mmoollllee\LaravelDeployer\Webserver;

/**
 * One line of a webserver check: what was looked at, how it turned out and, where
 * it helps, the evidence or the way out.
 *
 * The detail never carries the content of a file that turned out to be exposed —
 * the check would otherwise copy a leaked .env into a terminal and its scrollback.
 */
final readonly class Finding
{
    public function __construct(
        public Status $status,
        public string $label,
        public string $detail = '',
    ) {}
}

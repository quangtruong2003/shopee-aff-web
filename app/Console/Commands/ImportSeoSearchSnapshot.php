<?php

namespace App\Console\Commands;

use App\Services\SeoSearchInsights;
use Illuminate\Console\Command;
use Throwable;

class ImportSeoSearchSnapshot extends Command
{
    protected $signature = 'seo:import-search-snapshot';

    protected $description = 'Read an authorized GSC aggregate export from stdin (no credentials or private user records)';

    public function handle(SeoSearchInsights $insights): int
    {
        try {
            $json = stream_get_contents(STDIN, 1048577);
            if (! is_string($json) || strlen($json) > 1048576) {
                throw new \RuntimeException('Invalid input size.');
            }
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $insights->import($data);
        } catch (Throwable) {
            $this->error('Invalid snapshot. No report imported.');

            return self::FAILURE;
        }
        $this->info('Google Search Console snapshot imported; not a live API connection.');

        return self::SUCCESS;
    }
}

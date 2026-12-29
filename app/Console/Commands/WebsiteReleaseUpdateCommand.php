<?php

namespace App\Console\Commands;

use App\Services\WebsiteReleaseService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

class WebsiteReleaseUpdateCommand extends Command
{
    protected $signature = 'website:release-update';

    protected $description = 'Install the latest published stable website release if unattended updates are enabled.';

    public function handle(WebsiteReleaseService $releases): int
    {
        if ($this->callSilent('website:updates-enabled') !== self::SUCCESS) {
            $this->info('Automatic release update skipped.');

            return self::SUCCESS;
        }

        try {
            $release = $releases->latest();
            if ($release === null || $release['commit'] === config('app.commit')) {
                $this->info('No new published website release.');

                return self::SUCCESS;
            }

            $script = (string) config('services.deploy.script_path', '/app/scripts/deploy.sh');
            $output = (string) config('services.deploy.output_log', '/var/tmp/stemmechanics_deploy.log');
            // Arguments are passed as an array; never execute release metadata in a shell.
            // The deployment script re-checks the option, the tag and ancestry under its shared lock.
            $logFailed = false;
            $result = Process::path(base_path())->timeout(7200)->run(
                [$script, '--auto-release', $release['version'], $release['commit']],
                static function (string $type, string $buffer) use ($output, &$logFailed): void {
                    // Do not interrupt an in-progress deployment if only its log becomes unwritable.
                    if (@file_put_contents($output, $buffer, FILE_APPEND | LOCK_EX) === false) {
                        $logFailed = true;
                    }
                },
            );

            if ($logFailed) {
                Log::warning('Automatic website deployment log could not be written.');
            }
            if (! $result->successful()) {
                Log::error('Automatic website release deployment failed. See the deployment log.', [
                    'version' => $release['version'],
                    'exit_code' => $result->exitCode(),
                ]);
                $this->error('Automatic release deployment failed. See the deployment log.');

                return self::FAILURE;
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            Log::error('Automatic website release check failed.', ['message' => $exception->getMessage()]);
            $this->error('Automatic release check failed; see the application log.');

            return self::FAILURE;
        }
    }
}

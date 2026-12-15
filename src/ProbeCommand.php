<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/** Keep native command output private. Only the caller can interpret a bounded response. */
final class ProbeCommand
{
    public static function run(array $argv, string $root, string &$output, int $timeout = 30, array $env = []): array
    {
        $process = new Process($argv, $root, $env, timeout: $timeout);
        $process->disableOutput();
        $output = $stderr = '';
        $overflow = false;
        $reason = null;
        try {
            $process->run(static function (string $type, string $data) use (&$output, &$stderr, &$overflow): void {
                if (Process::ERR === $type) {
                    $stderr .= substr($data, 0, 4096 - strlen($stderr));

                    return;
                }
                $remaining = 1024 * 1024 - strlen($output);
                $overflow = $overflow || strlen($data) > $remaining;
                $output .= substr($data, 0, $remaining);
            });
            if ($overflow) {
                $reason = 'output_limit';
            } elseif (!$process->isSuccessful()) {
                $reason = 'command_failed';
            }
        } catch (ProcessTimedOutException) {
            $reason = 'timeout';
        } catch (\Symfony\Component\Process\Exception\RuntimeException) {
            $reason = 'unavailable';
        }

        $result = [
            'status' => null === $reason ? 'completed' : 'incomplete',
            'argv' => $argv,
            'exit_code' => $process->getExitCode(),
            'output_truncated' => $overflow,
            'reason' => $reason,
        ];
        // Mate's full message may contain an application-defined invocation. Only report version numbers.
        if ('command_failed' === $reason && preg_match('/Mate is running under PHP "(\d+\.\d+(?:\.\d+)?)" but this project expects PHP "(\d+\.\d+)"/', $stderr, $match)) {
            $result['reason'] = 'php_version_mismatch';
            $result['summary'] = sprintf('Mate is running under PHP %s but this project expects PHP %s. Retry in application PHP.', $match[1], $match[2]);
        }

        return $result;
    }
}

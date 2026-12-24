<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Source;

use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Fact;
use Minspec\Symple\Contract\FactSource;
use Minspec\Symple\Contract\NodeId;
use Minspec\Symple\Contract\Observation;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Symfony\Component\Yaml\Yaml;

/**
 * FactSource owning its own freshness scope over `translations/`, `assets/controllers/`,
 * and `.env` template key names (NEVER reading `.env.local` or secret values).
 *
 * Also extracts ambient protocol registrations (e.g. `Turbo.config.forms.confirm` /
 * `Turbo.setConfirmMethod` -> `handles_protocol` `protocol:turbo-confirm`) so forms
 * emitting `data-turbo-confirm` connect to their handling Stimulus controller without
 * ever naming it directly.
 */
final class AssetsAndTranslationsFactSource implements FactSource
{
    public function name(): string
    {
        return 'assets_and_translations';
    }

    public function plane(): Plane
    {
        return Plane::Disk;
    }

    public function observe(WorkspaceContext $context): Observation
    {
        $diskNodes = [];
        $bufferNodes = [];
        $facts = [];
        $blindSpots = [];
        $hashes = [];
        $completeness = Completeness::Complete;

        $assetFiles = array_values(array_unique(array_merge(
            $context->fileStore->listFiles(['assets/controllers'], '_controller.js'),
            $context->fileStore->listFiles(['assets/controllers'], '_controller.ts'),
            $context->fileStore->listFiles(['assets/controllers'], '-controller.js'),
            $context->fileStore->listFiles(['assets/controllers'], '-controller.ts'),
        )));
        sort($assetFiles, SORT_STRING);

        $translationFiles = array_values(array_unique(array_merge(
            $context->fileStore->listFiles(['translations'], '.yaml'),
            $context->fileStore->listFiles(['translations'], '.yml'),
        )));
        sort($translationFiles, SORT_STRING);

        foreach ($assetFiles as $rel) {
            if (!$context->budget->consume(1)) {
                $completeness = Completeness::Partial;
                $blindSpots[] = new BlindSpot($this->name(), Plane::Disk, 'budget_exhausted', 'Budget exhausted while scanning Stimulus controllers.', $rel);
                break;
            }
            try {
                $raw = $context->fileStore->read($rel);
            } catch (\Throwable $e) {
                $completeness = Completeness::Partial;
                $blindSpots[] = new BlindSpot($this->name(), Plane::Disk, 'read_error', $e->getMessage(), $rel);
                continue;
            }
            $hashes['disk:'.$rel] = hash('sha256', $raw);
            $this->extractStimulus($rel, $raw, Plane::Disk, $diskNodes, $facts);
        }

        foreach ($translationFiles as $rel) {
            if (!$context->budget->consume(1)) {
                $completeness = Completeness::Partial;
                $blindSpots[] = new BlindSpot($this->name(), Plane::Disk, 'budget_exhausted', 'Budget exhausted while scanning translation files.', $rel);
                break;
            }
            try {
                $raw = $context->fileStore->read($rel);
            } catch (\Throwable $e) {
                $completeness = Completeness::Partial;
                $blindSpots[] = new BlindSpot($this->name(), Plane::Disk, 'read_error', $e->getMessage(), $rel);
                continue;
            }
            $hashes['disk:'.$rel] = hash('sha256', $raw);
            if (!$this->extractTranslations($rel, $raw, Plane::Disk, $diskNodes, $blindSpots)) {
                $completeness = Completeness::Partial;
            }
        }

        // Declared env var KEY names ONLY from `.env` template (never `.env.local` or values).
        if ($context->fileStore->isFile('.env') && !$context->fileStore->isLink('.env')) {
            if (!$context->budget->consume(1)) {
                $completeness = Completeness::Partial;
                $blindSpots[] = new BlindSpot($this->name(), Plane::Disk, 'budget_exhausted', 'Budget exhausted before scanning .env key declarations.', '.env');
            } else {
                try {
                    $rawEnv = $context->fileStore->read('.env');
                    $hashes['disk:.env.keys'] = $this->extractEnvKeys($rawEnv, $diskNodes);
                } catch (\Throwable $e) {
                    $completeness = Completeness::Partial;
                    $blindSpots[] = new BlindSpot($this->name(), Plane::Disk, 'read_error', 'Failed to read .env template keys: '.$e->getMessage(), '.env');
                }
            }
        }

        // Buffered asset / translation overrides onto Plane::Buffer.
        foreach ($context->bufferedPaths() as $rel) {
            $isStimulusController = str_starts_with($rel, 'assets/controllers/') && (
                str_ends_with($rel, '_controller.js')
                || str_ends_with($rel, '_controller.ts')
                || str_ends_with($rel, '-controller.js')
                || str_ends_with($rel, '-controller.ts')
            );
            if ($isStimulusController) {
                if (!$context->budget->consume(1)) {
                    $completeness = Completeness::Partial;
                    $blindSpots[] = new BlindSpot($this->name(), Plane::Buffer, 'budget_exhausted', 'Budget exhausted while scanning buffered Stimulus controllers.', $rel);
                    break;
                }
                $raw = $context->buffers[$rel];
                $hashes['buffer:'.$rel] = hash('sha256', $raw);
                $this->extractStimulus($rel, $raw, Plane::Buffer, $bufferNodes, $facts);
            } elseif (str_starts_with($rel, 'translations/') && (str_ends_with($rel, '.yaml') || str_ends_with($rel, '.yml'))) {
                if (!$context->budget->consume(1)) {
                    $completeness = Completeness::Partial;
                    $blindSpots[] = new BlindSpot($this->name(), Plane::Buffer, 'budget_exhausted', 'Budget exhausted while scanning buffered translations.', $rel);
                    break;
                }
                $raw = $context->buffers[$rel];
                $hashes['buffer:'.$rel] = hash('sha256', $raw);
                if (!$this->extractTranslations($rel, $raw, Plane::Buffer, $bufferNodes, $blindSpots)) {
                    $completeness = Completeness::Partial;
                }
            }
        }

        ksort($hashes, SORT_STRING);
        $meta = [];
        if ([] !== $bufferNodes) {
            $meta['plane_nodes'] = [Plane::Buffer->value => $bufferNodes];
        }

        return new Observation(
            source: $this->name(),
            plane: Plane::Disk,
            completeness: $completeness,
            freshnessToken: hash('sha256', json_encode($hashes, JSON_THROW_ON_ERROR)),
            nodes: $diskNodes,
            facts: $facts,
            blindSpots: $blindSpots,
            meta: $meta,
        );
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param list<Fact>                          $facts
     */
    private function extractStimulus(string $rel, string $raw, Plane $plane, array &$nodes, array &$facts): void
    {
        $ctrlName = NodeId::stimulusName($rel);
        $stimId = NodeId::canonical('stimulus', $ctrlName);
        $isSynapse = str_contains($raw, 'TypedController') || str_contains($raw, 'WatchedController');

        $nodes[$stimId] = [
            'id' => $stimId,
            'kind' => 'stimulus',
            'name' => $ctrlName,
            'file' => $rel,
            'defined' => true,
            'synapse' => $isSynapse,
        ];

        // Text can occur in a comment or behind a runtime flag. It only suggests ownership.
        $mechanisms = [];
        if (str_contains($raw, 'Turbo.config.forms.confirm')) {
            $mechanisms[] = 'Turbo.config.forms.confirm';
        }
        if (str_contains($raw, 'setConfirmMethod')) {
            $mechanisms[] = 'Turbo.setConfirmMethod';
        }
        if ([] !== $mechanisms) {
            $protoId = NodeId::canonical('protocol', 'turbo-confirm');
            $nodes[$protoId] = ['id' => $protoId, 'kind' => 'protocol', 'name' => 'turbo-confirm'];
            $facts[] = new Fact(
                subject: $stimId,
                relation: 'handles_protocol',
                object: $protoId,
                plane: $plane,
                certainty: Certainty::Heuristic,
                source: $this->name(),
                evidence: [
                    'file' => $rel,
                    'mechanisms' => $mechanisms,
                ],
            );
        }
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param list<BlindSpot>                     $blindSpots
     */
    private function extractTranslations(string $rel, string $raw, Plane $plane, array &$nodes, array &$blindSpots): bool
    {
        try {
            $parsed = Yaml::parse($raw, Yaml::PARSE_DATETIME_AS_STRING);
        } catch (\Throwable $e) {
            $blindSpots[] = new BlindSpot($this->name(), $plane, 'parse_incomplete', 'Translation YAML parse error: '.$e->getMessage(), $rel);

            return false;
        }
        if (!is_array($parsed)) {
            return true;
        }
        $base = basename($rel);
        $parts = explode('.', $base);
        $domain = '' !== ($parts[0] ?? '') ? $parts[0] : 'messages';
        $keys = [];
        $this->flattenYamlKeys($parsed, '', $keys);
        foreach ($keys as $key) {
            $trId = NodeId::canonical('translation', $domain.':'.$key);
            $nodes[$trId] = [
                'id' => $trId,
                'kind' => 'translation',
                'name' => $domain.':'.$key,
                'domain' => $domain,
                'key' => $key,
                'file' => $rel,
                'defined' => true,
            ];
        }

        return true;
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $out
     */
    private function flattenYamlKeys(array $data, string $prefix, array &$out): void
    {
        foreach ($data as $k => $v) {
            $full = '' === $prefix ? (string) $k : $prefix.'.'.(string) $k;
            if (is_array($v) && [] !== $v && !array_is_list($v)) {
                $this->flattenYamlKeys($v, $full, $out);
            } else {
                $out[] = $full;
            }
        }
    }

    /** @param array<string, array<string, mixed>> $nodes */
    private function extractEnvKeys(string $rawEnv, array &$nodes): string
    {
        $names = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $rawEnv)) as $line) {
            $trimmed = ltrim($line);
            if ('' === $trimmed || '#' === $trimmed[0]) {
                continue;
            }
            if (str_starts_with($trimmed, 'export ')) {
                $trimmed = ltrim(substr($trimmed, 7));
            }
            $eq = strpos($trimmed, '=');
            if (false === $eq || 0 === $eq) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $eq));
            if ('' === $key || strspn($key, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_') !== strlen($key) || ctype_digit($key[0])) {
                continue;
            }
            $names[] = $key;
            $envId = NodeId::canonical('env_var', $key);
            $nodes[$envId] = [
                'id' => $envId,
                'kind' => 'env_var',
                'name' => $key,
                'declared_in_env' => true,
            ];
        }
        sort($names, SORT_STRING);

        return hash('sha256', implode("\n", $names));
    }
}

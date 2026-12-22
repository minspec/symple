<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Minspec\Symple\Preparation\PreparationSnapshot;

/**
 * Resolves Symfony DI service, interface alias, and concrete class bindings from
 * Symple's freshness-verified compiled dev container reference without booting
 * application PHP.
 */
final class ServiceResolver
{
    private readonly PreparationSnapshot $snapshot;

    public function __construct(private readonly ProjectInspector $inspector = new ProjectInspector())
    {
        $this->snapshot = new PreparationSnapshot();
    }

    public function resolve(string $directory, string $query): array
    {
        $normalizedQuery = ltrim(trim($query), '\\');
        if ('' === $normalizedQuery) {
            throw new \InvalidArgumentException('Service query must be a non-empty service ID, interface, or class name.');
        }

        $root = $this->inspector->root($directory);
        $layout = $this->snapshot->layout($root);
        $paths = PreparationSnapshot::pathsFor($layout['state_dir']);
        $before = $this->snapshot->readiness($root);

        if (!$before['enabled'] || !$before['fresh'] || !is_string($before['generation'] ?? null)) {
            $reason = $before['summary'] ?? 'Compiled Symfony container reference is not prepared.';

            return $this->incomplete($normalizedQuery, $reason);
        }

        $generation = $before['generation'];
        try {
            $raw = $this->snapshot->readFile($root, $paths['reference'], PreparationSnapshot::MAX_OUTPUT_BYTES);
            $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return $this->incomplete(
                $normalizedQuery,
                'Prepared Symfony container reference is missing or unreadable. Run symple prepare --trust-project-code.',
            );
        }

        // byte-kitsune/mago-symfony-wiring emits schema_version '2' when no framework hook tags exist and '3' when present.
        if (!is_array($data)
            || !in_array($data['schema_version'] ?? null, ['2', '3'], true)
            || !is_array($data['definitions'] ?? null)
            || !is_array($data['aliases'] ?? null)) {
            return $this->incomplete($normalizedQuery, 'Prepared Symfony container reference has an unsupported schema.');
        }

        $after = $this->snapshot->readiness($root);
        if (!$after['enabled'] || !$after['fresh'] || ($after['generation'] ?? null) !== $generation) {
            return $this->incomplete(
                $normalizedQuery,
                'Symfony preparation changed during service binding inspection. Repeat after preparation completes.',
            );
        }

        /** @var array<string, array<string, mixed>> $definitions */
        $definitions = $data['definitions'];
        /** @var array<string, string> $aliases */
        $aliases = $data['aliases'];
        ksort($definitions, SORT_STRING);
        ksort($aliases, SORT_STRING);

        $matchedKey = $this->findExactOrCaseInsensitive($normalizedQuery, $definitions, $aliases);

        $lowerQuery = strtolower($normalizedQuery);
        $classMatches = [];
        foreach ($definitions as $sid => $defn) {
            $class = $defn['class'] ?? null;
            if (is_string($class) && strtolower(ltrim($class, '\\')) === $lowerQuery) {
                $classMatches[] = $sid;
            }
        }
        sort($classMatches, SORT_STRING);

        if (null === $matchedKey && 1 === count($classMatches)) {
            $matchedKey = $classMatches[0];
        }

        if (null === $matchedKey) {
            $reason = count($classMatches) > 1
                ? sprintf("Multiple services share class '%s'; select a specific service ID.", $normalizedQuery)
                : sprintf("No compiled service or alias matches '%s'.", $normalizedQuery);

            return [
                'status' => 'completed',
                'summary' => $reason,
                'query' => $normalizedQuery,
                'found' => false,
                'complete' => true,
                'preparation_generation' => $generation,
                'service_id' => null,
                'resolved_class' => null,
                'alias_chain' => [],
                'dependencies' => [],
                'tags' => new \stdClass(),
                'consumers' => [],
                'matches' => $classMatches,
                'reason' => $reason,
            ];
        }

        [$resolvedId, $aliasChain] = $this->resolveAliasChain($matchedKey, $definitions, $aliases);
        $defn = null !== $resolvedId && isset($definitions[$resolvedId]) && is_array($definitions[$resolvedId])
            ? $definitions[$resolvedId]
            : null;
        $resolvedClass = is_array($defn) && is_string($defn['class'] ?? null) ? $defn['class'] : null;
        $rawTags = is_array($defn) && is_array($defn['tags'] ?? null) && !array_is_list($defn['tags'])
            ? $defn['tags']
            : [];

        $dependencies = [];
        if (is_array($defn) && is_array($defn['arguments'] ?? null)) {
            foreach ($defn['arguments'] as $position => $depId) {
                if (!is_string($depId) || '' === $depId) {
                    continue;
                }
                [$depResolved] = $this->resolveAliasChain($depId, $definitions, $aliases);
                $depClass = null !== $depResolved && isset($definitions[$depResolved]['class']) && is_string($definitions[$depResolved]['class'])
                    ? $definitions[$depResolved]['class']
                    : null;
                $dependencies[] = [
                    'position' => (int) $position,
                    'service_id' => $depId,
                    'resolved_service_id' => $depResolved,
                    'resolved_class' => $depClass,
                ];
            }
        }

        $targetIds = array_fill_keys($aliasChain, true);
        if (null !== $resolvedId) {
            $targetIds[$resolvedId] = true;
        }

        $consumers = [];
        foreach ($definitions as $consumerId => $consumerDefn) {
            $args = $consumerDefn['arguments'] ?? null;
            if (!is_array($args)) {
                continue;
            }
            $consumerClass = is_string($consumerDefn['class'] ?? null) ? $consumerDefn['class'] : null;
            foreach ($args as $position => $argId) {
                if (!is_string($argId) || '' === $argId) {
                    continue;
                }
                [$argResolved] = $this->resolveAliasChain($argId, $definitions, $aliases);
                if (isset($targetIds[$argId]) || (null !== $argResolved && isset($targetIds[$argResolved]))) {
                    $consumers[] = [
                        'service_id' => $consumerId,
                        'class' => $consumerClass,
                        'position' => (int) $position,
                        'injected_id' => $argId,
                    ];
                }
            }
        }

        $allMatches = $classMatches;
        $allMatches[] = $matchedKey;
        if (null !== $resolvedId) {
            $allMatches[] = $resolvedId;
        }
        $allMatches = array_values(array_unique($allMatches));
        sort($allMatches, SORT_STRING);

        $summary = null !== $resolvedClass
            ? sprintf("Resolved '%s' to service '%s' (%s).", $normalizedQuery, (string) $resolvedId, $resolvedClass)
            : sprintf("Resolved '%s' to service '%s'.", $normalizedQuery, (string) ($resolvedId ?? $matchedKey));

        return [
            'status' => 'completed',
            'summary' => $summary,
            'query' => $normalizedQuery,
            'found' => true,
            'complete' => true,
            'preparation_generation' => $generation,
            'service_id' => $resolvedId,
            'resolved_class' => $resolvedClass,
            'alias_chain' => $aliasChain,
            'dependencies' => $dependencies,
            'tags' => [] === $rawTags ? new \stdClass() : $rawTags,
            'consumers' => $consumers,
            'matches' => $allMatches,
            'reason' => null,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $definitions
     * @param array<string, string>               $aliases
     */
    private function findExactOrCaseInsensitive(string $needle, array $definitions, array $aliases): ?string
    {
        if (isset($definitions[$needle]) || isset($aliases[$needle])) {
            return $needle;
        }
        $lowered = strtolower($needle);
        foreach (array_keys($definitions) as $key) {
            if (strtolower($key) === $lowered) {
                return $key;
            }
        }
        foreach (array_keys($aliases) as $key) {
            if (strtolower($key) === $lowered) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @param array<string, array<string, mixed>> $definitions
     * @param array<string, string>               $aliases
     *
     * @return array{0: ?string, 1: list<string>}
     */
    private function resolveAliasChain(string $startId, array $definitions, array $aliases): array
    {
        $chain = [$startId];
        $current = $startId;
        $seen = [$startId => true];
        while (!isset($definitions[$current]) && isset($aliases[$current])) {
            $target = $aliases[$current];
            if (isset($seen[$target])) {
                return [null, $chain];
            }
            $seen[$target] = true;
            $chain[] = $target;
            $current = $target;
        }

        return [isset($definitions[$current]) ? $current : null, $chain];
    }

    private function incomplete(string $query, string $reason): array
    {
        return [
            'status' => 'incomplete',
            'summary' => $reason,
            'query' => $query,
            'found' => false,
            'complete' => false,
            'preparation_generation' => null,
            'service_id' => null,
            'resolved_class' => null,
            'alias_chain' => [],
            'dependencies' => [],
            'tags' => new \stdClass(),
            'consumers' => [],
            'matches' => [],
            'reason' => $reason,
            'next_steps' => [
                'In an authorized, trusted application, run symple prepare --trust-project-code in its PHP environment.',
            ],
        ];
    }
}

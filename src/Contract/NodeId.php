<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * Single canonical node-ID and Stimulus identifier normalizer shared across all sources and observers.
 */
final class NodeId
{
    public static function canonical(string $kind, string $name): string
    {
        $normalizedKind = strtolower(trim($kind));
        $normalizedName = trim($name);

        if (in_array($normalizedKind, ['symbol', 'service', 'entity', 'event', 'message', 'attribute', 'form', 'test'], true)) {
            $normalizedName = ltrim($normalizedName, '\\');
        } elseif ('template' === $normalizedKind) {
            $normalizedName = ltrim(str_replace('\\', '/', $normalizedName), '/');
        } elseif ('protocol' === $normalizedKind) {
            $normalizedName = strtolower(str_replace('_', '-', trim($normalizedName)));
        }

        return $normalizedKind.':'.$normalizedName;
    }

    public static function normalize(string $id): string
    {
        $parsed = self::parse($id);
        if (null === $parsed) {
            return trim($id);
        }

        return self::canonical($parsed['kind'], $parsed['name']);
    }

    public static function stimulusName(string $raw): string
    {
        $value = str_replace('\\', '/', trim($raw));
        if (str_starts_with($value, 'assets/controllers/')) {
            $value = substr($value, strlen('assets/controllers/'));
        }
        foreach (['_controller.ts', '_controller.js', '-controller.ts', '-controller.js'] as $suffix) {
            if (str_ends_with($value, $suffix)) {
                $value = substr($value, 0, -strlen($suffix));
                break;
            }
        }
        $value = str_replace('/', '--', $value);
        $value = str_replace('_', '-', $value);

        return strtolower(trim($value, '-'));
    }

    /** @return array{kind: string, name: string}|null */
    public static function parse(string $id): ?array
    {
        $trimmed = trim($id);
        $pos = strpos($trimmed, ':');
        if (false === $pos || 0 === $pos || $pos === strlen($trimmed) - 1) {
            return null;
        }
        $kind = strtolower(substr($trimmed, 0, $pos));
        if (!preg_match('/\A[a-z][a-z0-9_]*\z/', $kind)) {
            return null;
        }
        $name = substr($trimmed, $pos + 1);

        return ['kind' => $kind, 'name' => $name];
    }
}

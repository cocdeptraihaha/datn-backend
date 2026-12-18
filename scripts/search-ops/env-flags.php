<?php

declare(strict_types=1);

/**
 * Updates only approved .env flag lines for the hybrid search rollout.
 * All other content, line endings, permissions, and ownership are preserved.
 */

function envFlagFail(string $code, int $exitCode = 1): never
{
    fwrite(STDERR, 'error='.$code."\n");
    exit($exitCode);
}

final class EnvFlagError extends RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}

if (PHP_SAPI !== 'cli') {
    envFlagFail('cli_only');
}

$allowedKeys = ['SEMANTIC_INDEXING_ENABLED', 'SEMANTIC_SEARCH_ENABLED'];
$file = null;
$updates = [];

for ($index = 1; $index < $argc; $index++) {
    $argument = (string) $argv[$index];

    if (str_starts_with($argument, '--file=')) {
        $file = substr($argument, 7);

        continue;
    }

    if (str_starts_with($argument, '--set=')) {
        $pair = substr($argument, 6);

        if (substr_count($pair, '=') !== 1) {
            envFlagFail('invalid_set_argument');
        }

        [$key, $value] = explode('=', $pair, 2);

        if (! in_array($key, $allowedKeys, true)) {
            envFlagFail('unsupported_flag');
        }

        $normalized = strtolower(trim($value));

        if (! in_array($normalized, ['true', 'false'], true)) {
            envFlagFail('invalid_flag_value');
        }

        $updates[$key] = $normalized;

        continue;
    }

    envFlagFail('unsupported_argument');
}

if (! is_string($file) || $file === '' || $updates === []) {
    envFlagFail('missing_arguments');
}

if (! file_exists($file)) {
    envFlagFail('env_file_missing');
}

if (is_link($file)) {
    envFlagFail('env_symlink_refused');
}

if (! is_file($file)) {
    envFlagFail('env_file_invalid');
}

$realFile = realpath($file);

if ($realFile === false) {
    envFlagFail('env_path_invalid');
}

$originalFull = file_get_contents($realFile);

if ($originalFull === false) {
    envFlagFail('env_read_failed');
}

$bom = '';
$original = $originalFull;

if (str_starts_with($original, "\xEF\xBB\xBF")) {
    $bom = "\xEF\xBB\xBF";
    $original = substr($original, 3);
}

$eol = str_contains($original, "\r\n") ? "\r\n" : "\n";
$seen = array_fill_keys(array_keys($updates), false);

$updated = preg_replace_callback(
    '/^([ \t]*(?:export[ \t]+)?)(SEMANTIC_INDEXING_ENABLED|SEMANTIC_SEARCH_ENABLED)([ \t]*=[ \t]*)([^\r\n#]*?)([ \t]*(?:#[^\r\n]*)?)(\r?)$/m',
    static function (array $matches) use (&$seen, $updates): string {
        $key = $matches[2];

        if (! array_key_exists($key, $updates)) {
            return $matches[0];
        }

        $seen[$key] = true;

        return $matches[1].$key.$matches[3].$updates[$key].$matches[5].$matches[6];
    },
    $original,
);

if ($updated === null) {
    envFlagFail('env_update_failed');
}

foreach ($updates as $key => $value) {
    if ($seen[$key]) {
        continue;
    }

    if ($updated !== '' && preg_match('/\r?\n$/', $updated) !== 1) {
        $updated .= $eol;
    }

    $updated .= $key.'='.$value.$eol;
}

$updatedFull = $bom.$updated;

if ($updatedFull === $originalFull) {
    echo "env_changed=no\n";

    foreach ($updates as $key => $value) {
        echo $key.'='.$value."\n";
    }

    exit(0);
}

$permissions = fileperms($realFile);

if ($permissions === false) {
    envFlagFail('env_permissions_unknown');
}

$permissions &= 0777;
$owner = fileowner($realFile);
$group = filegroup($realFile);

if ($owner === false || $group === false) {
    envFlagFail('env_ownership_unknown');
}

$directory = dirname($realFile);
$temporary = tempnam($directory, '.env.search-ops.');

if ($temporary === false) {
    envFlagFail('env_temp_failed');
}

try {
    if (file_put_contents($temporary, $updatedFull, LOCK_EX) === false) {
        throw new EnvFlagError('env_write_failed');
    }

    if (! chmod($temporary, $permissions)) {
        throw new EnvFlagError('env_chmod_failed');
    }

    $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

    if ($isRoot) {
        if (! chown($temporary, $owner) || ! chgrp($temporary, $group)) {
            throw new EnvFlagError('env_ownership_failed');
        }
    } else {
        if (function_exists('posix_getegid') && posix_getegid() !== $group) {
            @chgrp($temporary, $group);
        }

        clearstatcache(true, $temporary);
        $tempStat = stat($temporary);

        if ($tempStat === false
            || (int) $tempStat['uid'] !== (int) $owner
            || (int) $tempStat['gid'] !== (int) $group) {
            throw new EnvFlagError('env_ownership_unpreserved');
        }
    }

    if (! rename($temporary, $realFile)) {
        throw new EnvFlagError('env_rename_failed');
    }

    $temporary = null;
    clearstatcache(true, $realFile);

    if (@file_get_contents($realFile) !== $updatedFull) {
        throw new EnvFlagError('env_verify_failed');
    }

    if ((fileperms($realFile) & 0777) !== $permissions) {
        throw new EnvFlagError('env_permissions_changed');
    }
} catch (EnvFlagError $error) {
    if (is_string($temporary) && file_exists($temporary)) {
        @unlink($temporary);
    }

    envFlagFail($error->errorCode);
} catch (Throwable) {
    if (is_string($temporary) && file_exists($temporary)) {
        @unlink($temporary);
    }

    envFlagFail('env_update_failed');
} finally {
    if (is_string($temporary) && file_exists($temporary)) {
        @unlink($temporary);
    }
}

echo "env_changed=yes\n";

foreach ($updates as $key => $value) {
    echo $key.'='.$value."\n";
}

exit(0);

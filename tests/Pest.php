<?php

declare(strict_types=1);

const LINKED_PACKAGES_BIN = __DIR__.'/../bin/linked-packages';

/**
 * A disposable workspace with bare remotes, working copies and projects.
 */
final class Workspace
{
    public readonly string $path;

    public function __construct()
    {
        $this->path = sys_get_temp_dir().'/linked-packages-'.bin2hex(random_bytes(6));
        mkdir($this->path.'/remotes', 0777, true);
        mkdir($this->path.'/scratch', 0777, true);
    }

    public function destroy(): void
    {
        exec('rm -rf '.escapeshellarg($this->path));
    }

    /** Creates a bare remote with one commit and clones it to $checkout (relative to the workspace). */
    /** @param array<string, string>|null $files */
    public function repository(string $name, string $checkout, ?array $files = null): string
    {
        $files ??= ['README.md' => "# {$name}\n"];
        $remote = "{$this->path}/remotes/{$name}.git";
        $seed = "{$this->path}/scratch/{$name}-seed";
        git($this->path, 'init', '--quiet', '--bare', '-b', 'main', $remote);
        git($this->path, 'clone', '--quiet', $remote, $seed);
        foreach ($files as $file => $contents) {
            is_dir(dirname("{$seed}/{$file}")) || mkdir(dirname("{$seed}/{$file}"), 0777, true);
            file_put_contents("{$seed}/{$file}", $contents);
        }
        git($seed, 'add', '.');
        git($seed, 'commit', '--quiet', '-m', 'initial');
        git($seed, 'push', '--quiet', 'origin', 'main');
        git($this->path, 'clone', '--quiet', $remote, "{$this->path}/{$checkout}");

        return "{$this->path}/{$checkout}";
    }

    /** Pushes $count new commits to the remote of $name. */
    public function advance(string $name, int $count = 1): void
    {
        $seed = "{$this->path}/scratch/{$name}-seed";
        for ($index = 0; $index < $count; $index++) {
            file_put_contents("{$seed}/change.txt", uniqid('', true));
            git($seed, 'add', '.');
            git($seed, 'commit', '--quiet', '-m', 'change '.$index);
        }
        git($seed, 'push', '--quiet', 'origin', 'main');
    }

    /** @param array<string, mixed> $composer */
    public function project(string $name, array $composer): string
    {
        $directory = "{$this->path}/{$name}";
        is_dir($directory) || mkdir($directory, 0777, true);
        file_put_contents("{$directory}/composer.json", json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $directory;
    }

    /** @param list<string> $urls */
    public static function paths(array $urls): array
    {
        return ['repositories' => array_map(fn (string $url): array => ['type' => 'path', 'url' => $url], $urls)];
    }
}

function git(string $directory, string ...$arguments): string
{
    $command = array_merge(['git', '-C', $directory], $arguments);
    $environment = [
        'GIT_AUTHOR_NAME' => 'Test', 'GIT_AUTHOR_EMAIL' => 'test@example.test',
        'GIT_COMMITTER_NAME' => 'Test', 'GIT_COMMITTER_EMAIL' => 'test@example.test',
        'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1',
        'PATH' => (string) getenv('PATH'), 'HOME' => sys_get_temp_dir(),
    ];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0) {
        throw new RuntimeException('git '.implode(' ', $arguments)." failed: {$output}");
    }

    return trim($output);
}

/**
 * Runs the command with stdin as an open pipe holding "y", like an attached terminal would.
 *
 * @return array{code: int, output: string}
 */
function linkedPackages(string $cwd, string ...$arguments): array
{
    return linkedPackagesWith([], $cwd, ...$arguments);
}

/**
 * @param  array<string, string>  $environment
 * @return array{code: int, output: string}
 */
function linkedPackagesWith(array $environment, string $cwd, string ...$arguments): array
{
    $environment += ['NO_COLOR' => '1', 'PATH' => (string) getenv('PATH'), 'HOME' => sys_get_temp_dir(), 'GIT_CONFIG_GLOBAL' => '/dev/null'];
    $process = proc_open(array_merge([PHP_BINARY, LINKED_PACKAGES_BIN], $arguments), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $environment);
    fwrite($pipes[0], "y\n");
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['code' => proc_close($process), 'output' => $output];
}

function head(string $directory): string
{
    return git($directory, 'rev-parse', 'HEAD');
}

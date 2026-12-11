<?php

declare(strict_types=1);

beforeEach(function () {
    $this->workspace = new Workspace;
});

afterEach(function () {
    $this->workspace->destroy();
});

it('reports repositories behind without changing them', function () {
    $package = $this->workspace->repository('alpha', 'alpha');
    $this->workspace->repository('beta', 'beta');
    $this->workspace->advance('alpha', 2);
    $app = $this->workspace->project('app', Workspace::paths(['../alpha', '../beta']));
    $before = head($package);

    $result = linkedPackages($app, 'status');

    expect($result['code'])->toBe(0)
        ->and($result['output'])->toContain('alpha [main]: 2 commit(s) behind')
        ->and($result['output'])->toContain('beta [main]: up to date')
        ->and(head($package))->toBe($before);
});

it('fast-forwards repositories that are behind', function () {
    $package = $this->workspace->repository('alpha', 'alpha');
    $this->workspace->repository('beta', 'beta');
    $this->workspace->advance('alpha');
    $app = $this->workspace->project('app', Workspace::paths(['../alpha', '../beta']));
    $before = head($package);

    $result = linkedPackages($app, 'pull');

    expect($result['code'])->toBe(0)
        ->and(head($package))->not->toBe($before)
        ->and($result['output'])->toContain('alpha [main]: '.substr($before, 0, 7).' → ')
        ->and($result['output'])->toContain('beta [main]: already up to date')
        ->and($result['output'])->toContain('Done: 1 repository(ies) updated.');
});

it('skips repositories with local changes', function () {
    $package = $this->workspace->repository('alpha', 'alpha');
    $this->workspace->advance('alpha');
    file_put_contents("{$package}/local.txt", 'work in progress');
    $app = $this->workspace->project('app', Workspace::paths(['../alpha']));
    $before = head($package);

    $result = linkedPackages($app, 'pull');

    expect($result['code'])->toBe(1)
        ->and($result['output'])->toContain('alpha: 1 local change(s); pull skipped')
        ->and(head($package))->toBe($before);
});

it('skips branches without upstream', function () {
    $package = $this->workspace->repository('alpha', 'alpha');
    git($package, 'checkout', '--quiet', '-b', 'experiment');
    $app = $this->workspace->project('app', Workspace::paths(['../alpha']));

    $result = linkedPackages($app, 'pull');

    expect($result['code'])->toBe(1)
        ->and($result['output'])->toContain("alpha: branch 'experiment' has no upstream; skipped");
});

it('refuses diverged history', function () {
    $package = $this->workspace->repository('alpha', 'alpha');
    $this->workspace->advance('alpha');
    file_put_contents("{$package}/local.txt", 'local commit');
    git($package, 'add', '.');
    git($package, '-c', 'user.name=Test', '-c', 'user.email=test@example.test', 'commit', '--quiet', '-m', 'local');
    $app = $this->workspace->project('app', Workspace::paths(['../alpha']));
    $before = head($package);

    $result = linkedPackages($app, 'pull');

    expect($result['code'])->toBe(1)
        ->and($result['output'])->toContain('alpha: pull failed (diverged history?)')
        ->and(head($package))->toBe($before);
});

it('pulls a monorepo once even when several packages come from it', function () {
    $this->workspace->repository('packages', 'packages', [
        'one/composer.json' => '{}', 'two/composer.json' => '{}',
    ]);
    $this->workspace->advance('packages');
    $app = $this->workspace->project('app', Workspace::paths(['../packages/*']));

    $result = linkedPackages($app, 'pull');

    expect($result['code'])->toBe(0)
        ->and(substr_count($result['output'], 'packages [main]'))->toBe(1)
        ->and($result['output'])->toContain('Done: 1 repository(ies) updated.');
});

it('accepts repositories declared as an object and absolute paths', function () {
    $package = $this->workspace->repository('alpha', 'alpha');
    $app = $this->workspace->project('app', ['repositories' => ['local-alpha' => ['type' => 'path', 'url' => $package], 'packagist.org' => false]]);

    $result = linkedPackages($app, 'status');

    expect($result['code'])->toBe(0)->and($result['output'])->toContain('alpha [main]: up to date');
});

it('warns about declared paths that do not exist or are not in git', function () {
    $this->workspace->repository('alpha', 'alpha');
    mkdir($this->workspace->path.'/loose');
    $app = $this->workspace->project('app', Workspace::paths(['../alpha', '../missing', '../loose']));

    $result = linkedPackages($app, 'status');

    expect($result['code'])->toBe(0)
        ->and($result['output'])->toContain("composer.json declares '../missing', but no directory matches it")
        ->and($result['output'])->toContain('loose')
        ->and($result['output'])->toContain('is not inside a git repository');
});

it('flags neighbouring projects that share a repository', function () {
    $this->workspace->repository('alpha', 'alpha');
    $this->workspace->advance('alpha');
    $app = $this->workspace->project('app', Workspace::paths(['../alpha']));
    $this->workspace->project('other-app', Workspace::paths(['../alpha']));
    $this->workspace->project('unrelated', Workspace::paths(['../nothing']));

    $status = linkedPackages($app, 'status');
    $hidden = linkedPackages($app, 'status', '--no-siblings');
    $pull = linkedPackages($app, 'pull');

    expect($status['output'])->toContain('also used by: other-app')
        ->and($status['output'])->not->toContain('unrelated')
        ->and($hidden['output'])->not->toContain('also used by')
        ->and($pull['output'])->toContain('note: also used by: other-app');
});

it('honours the exclude list from composer.json extra', function () {
    $this->workspace->repository('alpha', 'alpha');
    $this->workspace->repository('beta', 'beta');
    $app = $this->workspace->project('app', Workspace::paths(['../alpha', '../beta']) + [
        'extra' => ['linked-packages' => ['exclude' => ['beta']]],
    ]);

    $result = linkedPackages($app, 'status');

    expect($result['output'])->toContain('alpha [main]')->and($result['output'])->not->toContain('beta [main]');
});

it('works from another directory with --path', function () {
    $this->workspace->repository('alpha', 'alpha');
    $app = $this->workspace->project('app', Workspace::paths(['../alpha']));

    $result = linkedPackages(sys_get_temp_dir(), 'status', '--path='.$app);

    expect($result['code'])->toBe(0)->and($result['output'])->toContain('Linked packages of app');
});

it('runs git without any way to prompt', function () {
    $this->workspace->repository('alpha', 'alpha');
    $app = $this->workspace->project('app', Workspace::paths(['../alpha']));
    $fakeBin = $this->workspace->path.'/fake-bin';
    $log = $this->workspace->path.'/git-calls.log';
    mkdir($fakeBin);
    $realGit = trim((string) shell_exec('command -v git'));
    file_put_contents("{$fakeBin}/git", implode("\n", [
        '#!/usr/bin/env bash',
        'if IFS= read -r -t 1 line; then stdin="read:$line"; else stdin=eof; fi',
        'echo "prompt=$GIT_TERMINAL_PROMPT ssh=$GIT_SSH_COMMAND stdin=$stdin" >> '.escapeshellarg($log),
        'exec '.escapeshellarg($realGit).' "$@"',
        '',
    ]));
    chmod("{$fakeBin}/git", 0755);

    $result = linkedPackagesWith(['PATH' => $fakeBin.':'.getenv('PATH'), 'GIT_SSH_COMMAND' => 'ssh -i key'], $app, 'status');
    $calls = array_filter(explode("\n", (string) file_get_contents($log)));

    expect($result['code'])->toBe(0)
        ->and($calls)->not->toBeEmpty()
        ->and($calls)->each->toBe('prompt=0 ssh=ssh -i key -o BatchMode=yes stdin=eof');
});

it('says so when there is nothing to update', function () {
    $app = $this->workspace->project('app', ['require' => ['php' => '^8.2']]);

    $result = linkedPackages($app, 'pull');

    expect($result['code'])->toBe(0)->and($result['output'])->toContain('No path repositories found');
});

it('rejects invalid usage', function (array $arguments, int $code, string $message) {
    $app = $this->workspace->project('app', []);
    $empty = $this->workspace->path.'/empty';
    mkdir($empty);

    $result = linkedPackages(str_contains($message, 'composer.json') ? $empty : $app, ...$arguments);

    expect($result['code'])->toBe($code)->and($result['output'])->toContain($message);
})->with([
    'no command' => [[], 2, 'Usage:'],
    'unknown argument' => [['status', '--force'], 2, 'Unknown argument: --force'],
    'missing directory' => [['status', '--path=/does/not/exist'], 2, 'Directory not found'],
    'no composer.json' => [['status'], 2, 'composer.json not found or invalid'],
    'help' => [['--help'], 0, 'linked-packages status'],
    'version' => [['--version'], 0, 'linked-packages 0.1.1'],
]);

it('runs when invoked through the Composer vendor/bin proxy', function () {
    $directory = $this->workspace->path.'/vendor-bin';
    mkdir($directory);
    $source = "#!/usr/bin/env php\n<?php\n\nnamespace Composer;\n\n\$GLOBALS['_composer_bin_dir'] = __DIR__;\n\nreturn include '".LINKED_PACKAGES_BIN."';\n";
    file_put_contents($directory.'/linked-packages', $source);
    file_put_contents($directory.'/other-tool', $source);
    $run = function (string $script, string ...$arguments) {
        $process = proc_open(array_merge([PHP_BINARY, $script], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->workspace->path, ['PATH' => (string) getenv('PATH')]);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);

        return ['code' => proc_close($process), 'output' => $output];
    };

    $version = $run($directory.'/linked-packages', '--version');
    $unknown = $run($directory.'/linked-packages', 'bogus');
    $unrelated = $run($directory.'/other-tool', '--version');

    expect($version['output'])->toContain('linked-packages 0.1.1')
        ->and($version['code'])->toBe(0)
        ->and($unknown['code'])->toBe(2)
        ->and($unrelated['output'])->toBe('');
});

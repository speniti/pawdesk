<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

/**
 * La versione PHP di produzione (Dockerfile), risoluzione Composer
 * (composer.json + composer.lock) e CI (.github/) devono muoversi insieme
 * (#87): una divergenza silente porta dipendenze risolte per un runtime
 * diverso da quello eseguito in produzione o in CI.
 */
test('php minor version is aligned across dockerfile, composer, and github actions', function () {
    $dockerfile = file_get_contents(base_path('Dockerfile'));
    expect($dockerfile)->toBeString();

    preg_match_all('/^\s*FROM\s+(?:--[^\s]+\s+)?serversideup\/php:(\d+\.\d+)(?:\.\d+)?-/mi', $dockerfile, $dockerMatches);
    $dockerPhpMinors = array_values(array_unique($dockerMatches[1]));
    expect($dockerPhpMinors)->toHaveCount(1);
    $dockerPhpMinor = $dockerPhpMinors[0];

    /** @var array{require?: array<string, string>, config?: array{platform?: array<string, string>}} $composer */
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);

    $platformPhp = $composer['config']['platform']['php'] ?? null;
    expect($platformPhp)->toBeString();
    preg_match('/^(\d+\.\d+)\.\d+$/', (string) $platformPhp, $platformMatches);
    expect($platformMatches)->toHaveCount(2)
        ->and($platformMatches[1])->toBe($dockerPhpMinor);

    $expectedRequirePhp = '^'.$dockerPhpMinor;
    expect($composer['require']['php'] ?? null)->toBe($expectedRequirePhp);

    /** @var array{platform?: array<string, string>, 'platform-overrides'?: array<string, string>} $lock */
    $lock = json_decode((string) file_get_contents(base_path('composer.lock')), true, flags: JSON_THROW_ON_ERROR);
    expect($lock['platform']['php'] ?? null)->toBe($expectedRequirePhp)
        ->and($lock['platform-overrides']['php'] ?? null)->toBe($platformPhp);

    $githubFiles = array_merge(
        glob(base_path('.github/workflows/*.yml')) ?: [],
        glob(base_path('.github/workflows/*.yaml')) ?: [],
        glob(base_path('.github/actions/*/action.yml')) ?: [],
        glob(base_path('.github/actions/*/action.yaml')) ?: [],
        glob(base_path('.github/actions/*/*/action.yml')) ?: [],
        glob(base_path('.github/actions/*/*/action.yaml')) ?: [],
    );
    expect($githubFiles)->not->toBeEmpty();

    /**
     * @return list<array<string, mixed>>
     */
    $collectPhpSetupSteps = static function (mixed $node) use (&$collectPhpSetupSteps): array {
        if (! is_array($node)) {
            return [];
        }

        $steps = [];

        if (isset($node['uses']) && is_string($node['uses'])) {
            $uses = mb_trim($node['uses']);

            if (str_starts_with($uses, './.github/actions/setup') || str_starts_with($uses, 'shivammathur/setup-php')) {
                $steps[] = $node;
            }
        }

        foreach ($node as $child) {
            if (is_array($child)) {
                $steps = [...$steps, ...$collectPhpSetupSteps($child)];
            }
        }

        return $steps;
    };

    $checkedCount = 0;
    $violations = [];

    foreach ($githubFiles as $file) {
        $relative = str_replace(base_path().'/', '', $file);
        $parsed = Yaml::parseFile($file);
        $isCompositeAction = is_array($parsed) && ($parsed['runs']['using'] ?? null) === 'composite';

        foreach ($collectPhpSetupSteps($parsed) as $step) {
            $with = $step['with'] ?? null;

            if (! is_array($with) || ! array_key_exists('php-version', $with)) {
                $violations[] = $relative.': php-version mancante su '.$step['uses'];

                continue;
            }

            $version = $with['php-version'];

            if (! is_string($version)) {
                $violations[] = $relative.': php-version non quotato (tipo '.get_debug_type($version).')';

                continue;
            }

            if ($isCompositeAction && mb_trim($version) === '${{ inputs.php-version }}') {
                $inputDefault = $parsed['inputs']['php-version']['default'] ?? null;

                if ($inputDefault !== null && $inputDefault !== $dockerPhpMinor) {
                    $violations[] = $relative.': inputs.php-version.default='.$inputDefault;
                }

                continue;
            }

            $checkedCount++;

            if ($version !== $dockerPhpMinor) {
                $violations[] = $relative.': '.$version;
            }
        }
    }

    expect($checkedCount)->toBeGreaterThanOrEqual(5)
        ->and($violations)->toBe([]);
});

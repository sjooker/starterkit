<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Override;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

final class StarterkitSetupCommand extends Command
{
    #[Override]
    protected $signature = 'starterkit:setup';

    #[Override]
    protected $description = 'Interactive project setup for the starterkit';

    public function handle(): int
    {
        $this->printASCII();

        $this->ensureEnvFileExists();

        $appName = $this->promptAppName();
        $appUrl = $this->promptAppUrl();

        $database = $this->promptDatabaseConfig();

        $this->updateEnvValues([
            'APP_NAME' => $appName,
            'APP_URL' => $appUrl,
            ...$database,
        ]);

        $this->maybeGenerateAppKey();

        if ($this->shouldRunStep('composer install', ! File::exists(base_path('vendor/autoload.php')))) {
            $this->runProcess(['composer', 'install'], base_path());
        }

        if ($this->input->isInteractive()) {
            warning('Running migrations will modify the database.');

            $shouldMigrate = confirm('Run migrations now?', default: true);
            if ($shouldMigrate) {
                $this->guardAgainstRemoteDatabase();

                // Run migrations
                $this->runArtisanCommand(['migrate', '--ansi']);

                warning('Seeding may insert demo/default data.');

                if (confirm('Run database seeders now?', default: true)) {

                    $this->promptDefaultUserConfig();

                    $this->runArtisanCommand(['db:seed', '--ansi']);
                }
            }

            info('Generating README.md...');
            $this->generateProjectReadme($appName, $appUrl, $database);

            info('Cleaning up starterkit files...');
            $this->cleanupStarterkitFiles();
        }

        if ($this->shouldRunStep('npm install & build', ! File::isDirectory(base_path('node_modules')))) {
            $this->runProcess(['npm', 'install'], base_path());
            $this->runProcess(['npx', 'playwright', 'install'], base_path());
            $this->runProcess(['npm', 'run', 'build'], base_path());
        }

        if ($this->input->isInteractive()) {
            $this->maybeOfferHerdLink($appUrl);
        }

        info('Setup complete.');
        info('Open the project folder with: "cd '.basename(base_path()).'"');

        return self::SUCCESS;
    }

    private function printASCII(): void
    {
        $logo = <<<'ASCII'
                                                                          %%%
                                                                         %%%
                                                                         %%%
                                                                         %%%
 ++            @%%%%%%%%%%%             %%%%%%%%%%%             %%%%%%%%%%%%            @%%%%%%%%%%%
+++++          %%%%%%%%%%%%             %%%%%%%%%%%             %%%%%%%%%%%%            %%%%%%%%%%%%
 ++++++        %%%%     %%%             %%%     %%%             %%%@     %%%
   ++++++      %%%%     %%%             %%%     %%%             %%%@     %%%
     +++++     %%%%                     %%%     %%%             %%%@     %%%            %%%%%%%%%%@
    +++++      %%%%                     %%%     %%%             %%%@     %%%
  +++++        %%%%                     %%%     %%%             %%%@     %%%
+++++          %%%%%%%%%%%%             %%%%%%%%%%%             %%%%%%%%%%%%            ++++++++++++
 +++           @%%%%%%%%%%%             %%%%%%%%%%%             %%%%%%%%%%%%            ++++++++++++



               @%%%@      %%%%       @%%%     %%%%%%%%%%%%%%%     %%%@      @%%%@      @%%%%    %%%%
               @%%%@      %%%%       @%%%     %%%%%%%%%%%%%%%     %%%@      @%%%@      @%%%%    %%%%
               @%%%@      %%%%       @%%%     %%%%       %%%%     %%%@      @%%%@      @%%%%    %%%%
               @%%%@      %%%%       @%%%     %%%%       %%%%     %%%@      @%%%@      @%%%%    %%%%
               @%%%@      %%%%       @%%%     %%%%       %%%%     %%%@      @%%%@      @%%%%    %%%%
               @%%%@      %%%%       @%%%     %%%%       %%%%     %%%@      @%%%@      @%%%%    %%%%
               @%%%@      %%%%       @%%%     %%%%       %%%%     %%%@      @%%%@      @%%%%    @@%%
               @%%%@      %%%%       @%%%     %%%%       %%%%     %%%@      @%%%@      @%%%%
               @%%%@      %%%%       @%%%     %%%%       %%%%     %%%@      @%%%@      @%%%%    @@@@
               @%%%%%%%%%%%%%%%%%%%%%%%%%     %%%%%%%%%%%%%%%     %%%%%%%%%%%%%%%%%%%%%%%%%%    %%%%
               @%%%%%%%%%%%%%%%%%%%%%%%%%     %%%%%%%%%%%%%%%     %%%%%%%%%%%%%%%%%%%%%%%%%%    %%%%
ASCII;

        $this->line($logo);
    }

    private function ensureEnvFileExists(): void
    {
        if (File::exists(base_path('.env'))) {
            return;
        }

        $examplePath = base_path('.env.example');

        if (! File::exists($examplePath)) {
            throw new RuntimeException('Missing .env.example');
        }

        File::copy($examplePath, base_path('.env'));

        info('Created .env from .env.example.');
    }

    private function promptAppName(): string
    {
        return text(
            label: 'What is the name of your app?',
            default: '',
            required: true,
        );
    }

    private function promptAppUrl(): string
    {
        return text(
            label: 'What is the app URL?',
            default: 'http://'.basename(base_path()).'.test',
            required: true,
        );
    }

    /**
     * @return array<string, string>
     */
    private function promptDatabaseConfig(): array
    {
        $connection = select(
            label: 'Which database driver do you want to use?',
            options: [
                'mysql' => 'MySQL',
                'sqlite' => 'SQLite (local file)',
            ],
            default: 'mysql',
        );

        if ($connection === 'sqlite') {
            $sqlitePath = database_path('database.sqlite');

            if (! File::exists($sqlitePath)) {
                File::ensureDirectoryExists(dirname($sqlitePath));
                File::put($sqlitePath, '');
                info('Created database/database.sqlite.');
            }

            return [
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $sqlitePath,
                'DB_HOST' => '',
                'DB_PORT' => '',
                'DB_USERNAME' => '',
                'DB_PASSWORD' => '',
            ];
        }

        $folder = basename(base_path());
        $defaultDb = mb_trim(mb_strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $folder) ?? $folder), '_') ?: 'laravel';

        return [
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => text(label: 'Database name', default: $defaultDb, required: true),
            'DB_HOST' => text(label: 'Database host', default: '127.0.0.1', required: true),
            'DB_PORT' => text(label: 'Database port', default: '3306', required: true),
            'DB_USERNAME' => text(label: 'Database username', default: 'root', required: true),
            'DB_PASSWORD' => password(label: 'Database password (leave empty if none)'),
        ];
    }

    private function promptDefaultUserConfig(): bool
    {
        if (! confirm('Do you want to change the default user credentials?', default: true)) {
            return false;
        }

        $this->updateEnvValues([
            'DEFAULT_USER_FIRST_NAME' => text(label: 'First name', default: 'John', required: true),
            'DEFAULT_USER_LAST_NAME' => text(label: 'Last name', default: 'Doe', required: true),
            'DEFAULT_USER_EMAIL' => text(label: 'Email', default: 'admin@example.com', required: true),
            'DEFAULT_USER_PASSWORD' => text(label: 'Password', default: 'password', required: true),
        ]);

        return true;
    }

    /**
     * @param  array<string, string>  $values
     */
    private function updateEnvValues(array $values): void
    {
        $path = base_path('.env');
        $contents = File::get($path);

        foreach ($values as $key => $value) {
            $contents = $this->setEnvValue($contents, $key, $value);
        }

        File::put($path, $contents);

        // Refresh in-memory environment variables
        foreach ($values as $key => $value) {
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv("{$key}={$value}");
        }

        // Clear config
        $this->runArtisanCommand(['config:clear', '--ansi']);

        info('Updated .env values.');
    }

    private function setEnvValue(string $contents, string $key, string $value): string
    {
        $normalizedValue = $this->normalizeEnvValue($value);
        $pattern = '/^'.preg_quote($key, '/').'=.*/m';

        if (preg_match($pattern, $contents) === 1) {
            return (string) preg_replace($pattern, $key.'='.$normalizedValue, $contents);
        }

        $suffix = str_ends_with($contents, "\n") ? '' : "\n";

        return $contents.$suffix.$key.'='.$normalizedValue."\n";
    }

    private function normalizeEnvValue(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (preg_match('/\s|#|=|"/', $value) === 1) {
            return '"'.str_replace('"', '\"', $value).'"';
        }

        return $value;
    }

    private function maybeGenerateAppKey(): void
    {
        if ($this->readEnvValueFromFile('APP_KEY') !== '') {
            return;
        }

        $this->runArtisanCommand(['key:generate', '--ansi']);
    }

    private function shouldRunStep(string $label, bool $needed): bool
    {
        if (! $this->input->isInteractive() || ! $needed) {
            return false;
        }

        return confirm("Run `{$label}` now?", default: true);
    }

    private function isHerdAvailable(): bool
    {
        return (new ExecutableFinder)->find('herd') !== null;
    }

    private function resolveHerdLinkName(string $appUrl): string
    {
        $host = parse_url($appUrl, PHP_URL_HOST);

        if (is_string($host) && preg_match('/^([^.]+)\.test$/i', $host, $matches) === 1) {
            return $matches[1];
        }

        return basename(base_path());
    }

    private function maybeOfferHerdLink(string $appUrl): void
    {
        if (! $this->isHerdAvailable()) {
            note('If you want a dev server: run `composer run dev`.');

            return;
        }

        $linkName = $this->resolveHerdLinkName($appUrl);

        if (! confirm(
            label: "Link this site in Herd as `{$linkName}.test`? (runs `herd link {$linkName}`)",
            default: true,
        )) {
            note('If you want a dev server: run `composer run dev`.');

            return;
        }

        $this->runProcess(['herd', 'link', $linkName], base_path());

        info("Herd link created for http://{$linkName}.test");
    }

    private function guardAgainstRemoteDatabase(): void
    {
        $connection = $this->readEnvValueFromFile('DB_CONNECTION');
        $host = $this->readEnvValueFromFile('DB_HOST');

        if ($connection === 'sqlite') {
            return;
        }

        if (in_array($host, ['', '127.0.0.1', 'localhost'], true)) {
            return;
        }

        $message = "DB_HOST does not look local ({$host}). To avoid accidental changes, migrations/seeding are blocked.";
        error($message);

        throw new RuntimeException($message);
    }

    /**
     * @param  array<int, string>  $command
     */
    private function runArtisanCommand(array $command): void
    {
        $this->runProcess(array_merge([PHP_BINARY, 'artisan'], $command), base_path());
    }

    /**
     * @param  array<int, string>  $command
     */
    private function runProcess(array $command, string $workingDirectory): void
    {
        $process = new Process($command, $workingDirectory);
        $process->setTty(false);
        $process->setTimeout(null);
        $process->run();

        $output = $process->getOutput().$process->getErrorOutput();
        if ($output !== '') {
            $this->output->write($output);
        }

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Command failed: '.implode(' ', $command));
        }
    }

    /**
     * @param  array<string, string>  $databaseConfig
     */
    private function generateProjectReadme(string $appName, string $appUrl, array $databaseConfig): void
    {
        $boilerPath = base_path('README-boiler.md');

        if (! File::exists($boilerPath)) {
            return;
        }

        $folder = basename(base_path());

        $repoUrl = text(
            label: 'Git clone URL (git@github.com:org/repo.git)',
            placeholder: 'git@github.com:org/project.git',
            required: false,
        );

        if ($repoUrl === '') {
            $repoUrl = 'git@github.com:codewow/'.mb_strtolower($appName).'.git';
        }

        $dbDatabase = ($databaseConfig['DB_CONNECTION'] ?? '') === 'sqlite'
            ? 'database/database.sqlite'
            : (string) ($databaseConfig['DB_DATABASE'] ?? '');

        $content = str_replace(
            [':APP_NAME:', ':REPO_URL:', ':FOLDER:', ':PROJECT_NAME:', ':APP_URL:', ':DB_DATABASE:'],
            [$appName, $repoUrl, $folder, $folder, $appUrl, $dbDatabase],
            File::get($boilerPath),
        );

        preg_match_all('/:([A-Z][A-Z0-9_]*):/', $content, $matches);
        if ($matches[1] !== []) {
            $labels = array_map(fn (string $name): string => ":{$name}:", array_unique($matches[1]));
            warning('README-boiler still contains unreplaced placeholders: '.implode(', ', $labels));
        }

        File::put(base_path('README.md'), $content);
        File::delete($boilerPath);

        info('README.md generated; README-boiler.md removed.');
    }

    private function cleanupStarterkitFiles(): void
    {
        $paths = [base_path('README-boiler.md'), __FILE__];

        foreach ($paths as $path) {
            if (File::isFile($path)) {
                File::delete($path);
            } elseif (File::isDirectory($path)) {
                File::deleteDirectory($path);
            }
        }

        info('Cleanup complete.');
    }

    private function readEnvValueFromFile(string $key): string
    {
        $path = base_path('.env');

        if (! File::exists($path)) {
            return '';
        }

        $pattern = '/^'.preg_quote($key, '/').'=(.*)$/m';

        if (preg_match($pattern, File::get($path), $matches) !== 1) {
            return '';
        }

        $value = mb_trim($matches[1]);

        if ($value === '') {
            return '';
        }

        if (str_starts_with($value, '"') && str_ends_with($value, '"')) {
            return str_replace('\"', '"', mb_substr($value, 1, -1));
        }

        return $value;
    }
}

<?php

declare(strict_types=1);

namespace DbtTransformation;

use DbtTransformation\Configuration\ConfigDefinition;
use DbtTransformation\Configuration\SyncAction\DbtCompileDefinition;
use DbtTransformation\Configuration\SyncAction\DbtDocsDefinition;
use DbtTransformation\Configuration\SyncAction\DbtRunResultsDefinition;
use DbtTransformation\Configuration\SyncAction\GitRepositoryDefinition;
use DbtTransformation\DwhProvider\DwhConnectionTypeEnum;
use DbtTransformation\DwhProvider\DwhProviderFactory;
use DbtTransformation\Exception\ArtifactNotFoundException;
use DbtTransformation\FileDumper\OutputManifest\DbtManifestParser;
use DbtTransformation\FileDumper\OutputManifest\OutputManifestBigQuery;
use DbtTransformation\FileDumper\OutputManifest\OutputManifestInterface;
use DbtTransformation\FileDumper\OutputManifest\OutputManifestSnowflake;
use DbtTransformation\Helper\DbtCompileHelper;
use DbtTransformation\Helper\DbtDocsHelper;
use DbtTransformation\Helper\ParseDbtOutputHelper;
use DbtTransformation\Helper\ParseLogFileHelper;
use DbtTransformation\Helper\ProfilesHelper;
use DbtTransformation\Helper\YamlParseHelper;
use DbtTransformation\Service\ArtifactsService;
use DbtTransformation\Service\DbtLogService;
use DbtTransformation\Service\DbtService;
use DbtTransformation\Service\GitRepositoryService;
use ErrorException;
use Google\Cloud\BigQuery\BigQueryClient;
use Keboola\Component\BaseComponent;
use Keboola\Component\Config\BaseConfig;
use Keboola\Component\Manifest\ManifestManager;
use Keboola\Component\UserException;
use Keboola\SnowflakeDbAdapter\Connection;
use Keboola\StorageApi\Client as StorageClient;
use Psr\Log\LoggerInterface;
use Retry\Policy\CallableRetryPolicy;
use Retry\RetryProxy;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

class Component extends BaseComponent
{
    public const COMPONENT_ID = 'keboola.dbt-transformation';

    private GitRepositoryService $gitRepositoryService;
    private string $projectPath;
    private StorageClient $storageClient;
    private ArtifactsService $artifacts;
    private DwhProviderFactory $dwhProviderFactory;
    private RetryProxy $gitRetryProxy;

    public function __construct(LoggerInterface $logger)
    {
        parent::__construct($logger);

        $this->gitRetryProxy = new RetryProxy(new CallableRetryPolicy(function (Throwable $e) {
            return str_contains($e->getMessage(), 'shallow file has changed since we read it');
        }));

        $this->gitRepositoryService = new GitRepositoryService($this->getDataDir(), $this->gitRetryProxy);
        $this->storageClient = new StorageClient([
            'url' => $this->getConfig()->getStorageApiUrl(),
            'token' => $this->getConfig()->getStorageApiToken(),
        ]);
        $this->artifacts = new ArtifactsService(
            $this->storageClient,
            $this->getDataDir(),
            $this->getConfig()->getArtifactsOptions(),
        );
        $this->setProjectPath($this->getDataDir());
        $this->dwhProviderFactory = new DwhProviderFactory(
            $this->getLogger(),
        );
    }

    /**
     * @throws \Keboola\Component\UserException
     * @throws \Keboola\SnowflakeDbAdapter\Exception\SnowflakeDbAdapterException
     */
    protected function run(): void
    {
        $config = $this->getConfig();
        $this->cloneRepository($config);

        $provider = $this->dwhProviderFactory->getProvider($config, $this->projectPath);

        $executeSteps = $config->getExecuteSteps();
        array_unshift($executeSteps, 'dbt deps');

        $isDebugMode = getenv('KBC_COMPONENT_RUN_MODE') === 'debug';

        if ($provider->getDwhConnectionType() === DwhConnectionTypeEnum::REMOTE) {
            $profilesDir = $this->getProfilesPath($executeSteps);
            $provider->createDbtYamlFiles($profilesDir);
            $this->logProfilesYaml($profilesDir);
        } else {
            $provider->createDbtYamlFiles($this->projectPath);
            $this->logProfilesYaml($this->projectPath);
        }

        $dbtLogService = new DbtLogService($this->getLogger(), $this->projectPath . '/logs/dbt.log');

        try {
            foreach ($executeSteps as $step) {
                $this->executeStep($step, $provider->getDwhConnectionType());

                if ($isDebugMode) {
                    $dbtLogService->log();
                }
            }
        } finally {
            // Ensure dbt.log is flushed on failure; on success this is a no-op (offset already at EOF)
            if ($isDebugMode) {
                $dbtLogService->log();
            }
        }
        if ($config->showSqls()) {
            $this->logExecutedSqls();
        }

        if (!$config->hasRemoteDwh()) {
            $this->getOutputManifest($config->getWorkspaceCredentials())->dump($config->getExpectedOutputTables());
        }
    }

    /**
     * @param array<string, string> $workspaceCredentials
     * @throws \Keboola\SnowflakeDbAdapter\Exception\SnowflakeDbAdapterException
     * @throws UserException
     */
    public function getOutputManifest(array $workspaceCredentials): OutputManifestInterface
    {
        $manifestManager = new ManifestManager($this->getDataDir());
        $manifestConverter = new DbtManifestParser($this->projectPath);

        /** @var array<string, array<string, bool>> $dbtProjectYaml */
        $dbtProjectYaml = YamlParseHelper::parseUserYamlFile(
            sprintf('%s/dbt_project.yml', $this->projectPath),
            'dbt_project.yml',
        );
        $quoteIdentifier = $dbtProjectYaml['quoting']['identifier'] ?? false;

        if ($this->config->getEnvKbcComponentId() === 'keboola.dbt-transformation-local-bigquery') {
            $client = new BigQueryClient([
                'keyFile' => $workspaceCredentials['credentials'],
                'location' => $workspaceCredentials['region'],
            ]);
            return new OutputManifestBigQuery(
                $workspaceCredentials,
                $client,
                $manifestManager,
                $manifestConverter,
                $this->getLogger(),
                $this->config->getDataTypeSupport()->usingLegacyManifest(),
                $quoteIdentifier,
            );
        } else {
            if (isset($workspaceCredentials['privateKey'])) {
                $workspaceCredentials['password'] = '';
            }

            $connectionConfig = array_intersect_key(
                $workspaceCredentials,
                array_flip(['host', 'warehouse', 'database', 'user', 'password', 'privateKey']),
            );
            $connection = new Connection($connectionConfig);
            return new OutputManifestSnowflake(
                $workspaceCredentials,
                $connection,
                $manifestManager,
                $manifestConverter,
                $this->getLogger(),
                $this->config->getDataTypeSupport()->usingLegacyManifest(),
                $quoteIdentifier,
            );
        }
    }

    public function getConfig(): Config
    {
        /** @var Config $config */
        $config = parent::getConfig();
        return $config;
    }

    protected function getConfigClass(): string
    {
        return Config::class;
    }

    protected function getConfigDefinitionClass(): string
    {
        $configRaw = $this->getRawConfig();
        $action = $configRaw['action'] ?? 'run';

        return match ($action) {
            'dbtCompile' => DbtCompileDefinition::class,
            'dbtDocs' => DbtDocsDefinition::class,
            'dbtRunResults' => DbtRunResultsDefinition::class,
            'gitRepository' => GitRepositoryDefinition::class,
            default => ConfigDefinition::class,
        };
    }

    /**
     * @throws \Keboola\Component\UserException
     */
    private function getGitHubAppToken(Config $config): ?string
    {
        if (!$config->isGitOrganizationAuth()) {
            return null;
        }
        $token = $config->getGitHubAppToken();
        if ($token === null) {
            throw new UserException('GitHub App credentials are missing in the job configuration.');
        }

        return $token;
    }

    protected function setProjectPath(string $dataDir): void
    {
        $this->projectPath = sprintf('%s/%s', $dataDir, 'dbt-project');
    }

    /**
     * @throws \Keboola\Component\UserException
     */
    protected function cloneRepository(Config $config): void
    {
        $this->gitRepositoryService->clone(
            $config->getGitRepositoryUrl(),
            $config->getGitRepositoryBranch(),
            $config->getGitRepositoryUsername(),
            $config->getGitRepositoryPassword(),
            $config->getGitRepositoryFolder(),
            $this->getGitHubAppToken($config),
        );

        $branch = $this->gitRepositoryService->getCurrentBranch($this->projectPath);

        $this->getLogger()->info(sprintf(
            'Successfully cloned repository %s from branch %s (%s)',
            $config->getGitRepositoryUrl(),
            $branch['name'],
            $branch['ref'],
        ));
    }

    protected function logProfilesYaml(string $profilesDir): void
    {
        $profilesPath = sprintf('%s/profiles.yml', $profilesDir);
        if (!file_exists($profilesPath)) {
            return;
        }

        try {
            $profiles = Yaml::parseFile($profilesPath);
        } catch (ParseException $e) {
            $this->getLogger()->warning(sprintf('Could not parse profiles.yml for logging: %s', $e->getMessage()));
            return;
        }

        if (!is_array($profiles)) {
            return;
        }

        $resolved = ProfilesHelper::resolveEnvVars($profiles);
        $masked = ProfilesHelper::maskSensitiveValues($resolved);
        $this->getLogger()->info(sprintf("Generated profiles.yml:\n%s", Yaml::dump($masked, 5)));
    }

    protected function logExecutedSqls(): void
    {
        $sqls = (new ParseLogFileHelper(sprintf('%s/logs/dbt.log', $this->projectPath)))->getSqls();
        $this->getLogger()->info('Executed SQLs:');
        foreach ($sqls as $sql) {
            $this->getLogger()->info($sql);
        }
    }

    /**
     * @throws \Keboola\Component\UserException
     */
    protected function executeStep(string $step, DwhConnectionTypeEnum $dwhConnectionType): void
    {
        $this->getLogger()->info(sprintf('Executing command "%s"', $step));
        $dbtService = new DbtService($this->projectPath, $dwhConnectionType, $this->getLogger());
        if ($step === DbtService::COMMAND_DEPS) {
            //some deps could be installed from git, so retry for "shallow file has changed" is needed
            /** @var string $output */
            $output = $this->gitRetryProxy->call(function () use ($dbtService, $step): string {
                 return $dbtService->runCommand($step);
            });
        } else {
            $output = $dbtService->runCommand($step);
        }

        foreach (ParseDbtOutputHelper::getMessagesFromOutput($output) as $log) {
            $this->getLogger()->info($log);
        }

        if ($step === DbtService::COMMAND_DEBUG) {
            $lines = explode(PHP_EOL, $output);
            array_shift($lines); // remove the first json line
            foreach ($lines as $log) {
                $this->getLogger()->info($log);
            }
        }

        if ($step !== DbtService::COMMAND_DEPS && $step !== DbtService::COMMAND_DEBUG) {
            $this->artifacts->writeResults($this->projectPath, $step);
        }
    }

    /**
     * @return array<string, string>
     */
    protected function getSyncActions(): array
    {
        return [
            'dbtDocs' => 'actionDbtDocs',
            'dbtRunResults' => 'actionDbtRunResults',
            'dbtCompile' => 'actionDbtCompile',
            'gitRepository' => 'actionGitRepository',
        ];
    }

    /**
     * @return array<string, string>
     * @throws \Keboola\Component\UserException
     */
    protected function actionDbtDocs(): array
    {
        $artifactsOptions = $this->getConfig()->getArtifactsOptions();
        $isArchive = $artifactsOptions['zip'] ?? true;

        $componentId = (string) (getenv('KBC_COMPONENTID') ?: self::COMPONENT_ID);
        $configId = $this->getConfig()->getConfigId();
        $branchId = $this->getConfig()->getEnvKbcBranchId();

        try {
            if ($isArchive) {
                $this->artifacts->downloadLastRun($componentId, $configId, $branchId);
                $this->artifacts->checkIfCorrectStepIsDownloaded(DbtService::COMMAND_DOCS_GENERATE);

                $html = $this->artifacts->readFromFileInStep(DbtService::COMMAND_DOCS_GENERATE, 'index.html');
                $manifest = $this->artifacts->readFromFileInStep(DbtService::COMMAND_DOCS_GENERATE, 'manifest.json');
                $catalog = $this->artifacts->readFromFileInStep(DbtService::COMMAND_DOCS_GENERATE, 'catalog.json');

                $finalHtml = DbtDocsHelper::mergeHtml($html, $catalog, $manifest);
            } else {
                $this->artifacts->downloadByName('index.html', $componentId, $configId, $branchId);
                $finalHtml = $this->artifacts->readFromFile('index.html');
            }
        } catch (ArtifactNotFoundException $e) {
            throw new UserException(sprintf(
                '%s Run the component with "dbt docs generate" command enabled first.',
                $e->getMessage(),
            ));
        }

        return [
            'html' => $finalHtml,
        ];
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     * @throws \Keboola\Component\UserException|\JsonException
     */
    protected function actionDbtRunResults(): array
    {
        $artifactsOptions = $this->getConfig()->getArtifactsOptions();
        $isArchive = $artifactsOptions['zip'] ?? true;

        $componentId = (string) getenv('KBC_COMPONENTID') ?: self::COMPONENT_ID;
        $configId = $this->getConfig()->getConfigId();
        $branchId = $this->getConfig()->getEnvKbcBranchId();

        try {
            if ($isArchive) {
                $this->artifacts->downloadLastRun($componentId, $configId, $branchId);

                $runResultsStep = $this->artifacts->findLatestRunResultsStep();
                $manifestJson = $this->artifacts->readFromFileInStep($runResultsStep, 'manifest.json');
                /** @var array<string, mixed> $manifest */
                $manifest = (array) json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR);
                $runResultsJson = $this->artifacts->readFromFileInStep($runResultsStep, 'run_results.json');
                /** @var array<string, array<string, mixed>> $runResults */
                $runResults = (array) json_decode($runResultsJson, true, 512, JSON_THROW_ON_ERROR);
                $modelTimingFinal = DbtDocsHelper::getModelTiming($manifest, $runResults);
            } else {
                $this->artifacts->downloadByName('model_timing.json', $componentId, $configId, $branchId);
                $modelTimingFinalJson = $this->artifacts->readFromFile('model_timing.json');
                /** @var array<int, array<string, mixed>> $modelTimingFinal */
                $modelTimingFinal = (array) json_decode($modelTimingFinalJson, true, 512, JSON_THROW_ON_ERROR);
            }
        } catch (ArtifactNotFoundException $e) {
            throw new UserException(sprintf(
                '%s Run the component with "dbt run" or "dbt build" command enabled first.',
                $e->getMessage(),
            ));
        }

        return [
            'modelTiming' => $modelTimingFinal,
        ];
    }

    /**
     * @return array<string, array<int|string, string|false>>
     * @throws \Keboola\Component\UserException
     */
    protected function actionDbtCompile(): array
    {
        $artifactsOptions = $this->getConfig()->getArtifactsOptions();
        $isArchive = $artifactsOptions['zip'] ?? true;

        $componentId = (string) getenv('KBC_COMPONENTID') ?: self::COMPONENT_ID;
        $configId = $this->getConfig()->getConfigId();
        $branchId = $this->getConfig()->getEnvKbcBranchId();

        try {
            if ($isArchive) {
                $this->artifacts->downloadLastRun($componentId, $configId, $branchId);
                $runArtifactPath = $this->artifacts->getDownloadDir() . '/'
                    . $this->artifacts->findLatestRunResultsStep();
                $compiledFinal = DbtCompileHelper::getCompiledSqlFilesContent($runArtifactPath);
            } else {
                $this->artifacts->downloadByName('compiled_sql.json', $componentId, $configId, $branchId);
                $compiledSqlJson = $this->artifacts->readFromFile('compiled_sql.json');
                /** @var array<int|string, string|false> $compiledFinal */
                $compiledFinal = (array) json_decode($compiledSqlJson, true, 512, JSON_THROW_ON_ERROR);
            }
        } catch (ArtifactNotFoundException $e) {
            throw new UserException(sprintf(
                '%s Run the component with "dbt run" or "dbt build" command enabled first.',
                $e->getMessage(),
            ));
        }

        return [
            'compiled' => $compiledFinal,
        ];
    }

    /**
     * @return array<string, array<string, array<int, array<string, array<string, string>|string>>|string>>
     * @throws \Keboola\Component\UserException
     */
    protected function actionGitRepository(): array
    {
        $config = $this->getConfig();

        $this->gitRepositoryService->clone(
            $config->getGitRepositoryUrl(),
            $config->getGitRepositoryBranch(),
            $config->getGitRepositoryUsername(),
            $config->getGitRepositoryPassword(),
            gitHubAppToken: $this->getGitHubAppToken($config),
        );

        $branches = $this->gitRepositoryService->listRemoteBranches($this->projectPath);

        return [
            'repository' => [
                'url' => $config->getGitRepositoryUrl(),
                'branches' => $branches,
            ],
        ];
    }

    /**
     * @throws \Keboola\Component\UserException
     */
    protected function loadConfig(): void
    {
        $configClass = $this->getConfigClass();
        $configDefinitionClass = $this->getConfigDefinitionClass();
        $rawConfig = $this->getRawConfig();

        if ($configDefinitionClass === ConfigDefinition::class) {
            if ($this->isLegacyStepsStructure($rawConfig)) {
                $rawConfig = $this->changeLegacyStepsStructure($this->getRawConfig());
            }
        }

        try {
            /** @var BaseConfig $config */
            $config = new $configClass(
                $rawConfig,
                new $configDefinitionClass(),
            );
            $this->config = $config;
        } catch (InvalidConfigurationException $e) {
            throw new UserException($e->getMessage(), 0, $e);
        }
    }

    /**
     * @param array<string, array<string, array<string, array<int, string>>>> $rawConfig
     * @return array<string, array<string, array<string, array<int, array{step: string, active: true}|string>>>>
     */
    private function changeLegacyStepsStructure(array $rawConfig): array
    {
        foreach ($rawConfig['parameters']['dbt']['executeSteps'] as $key => $step) {
            /** @var string $step */
            $rawConfig['parameters']['dbt']['executeSteps'][$key] = [
                'step' => $step,
                'active' => true,
            ];
        }

        return $rawConfig;
    }

    /**
     * @param array<
     *     string, array<string, array<string, array<int, string|array{'step': string, 'active': bool}>>>
     * > $rawConfig
     */
    private function isLegacyStepsStructure(array $rawConfig): bool
    {
        return (isset($rawConfig['parameters']['dbt']['executeSteps'])
            && !empty($rawConfig['parameters']['dbt']['executeSteps'])
            && !is_array($rawConfig['parameters']['dbt']['executeSteps'][0]));
    }

    /**
     * @param string[] $executeSteps
     */
    private function getProfilesPath(array $executeSteps): string
    {
        $pattern = '/--profiles-dir\s+([^\s]+)/';
        $profilesDir = '';

        foreach ($executeSteps as $step) {
            if (preg_match($pattern, $step, $matches)) {
                if ($profilesDir !== '' && $profilesDir !== $matches[1]) {
                    throw new UserException('Multiple different --profiles-dir options found in dbt commands.');
                }

                $profilesDir = $matches[1];
            }
        }

        if (str_starts_with($profilesDir, '/')) {
            throw new UserException('Absolute path in --profiles-dir option is not allowed.');
        }

        $profilesDir = ltrim($profilesDir, './');

        if ($profilesDir === '') {
            return $this->projectPath;
        }

        return rtrim($this->projectPath, '/') . '/' . $profilesDir;
    }

    public static function setEnvironment(): void
    {
        error_reporting(E_ALL & ~E_DEPRECATED);

        set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): bool {
            if (!(error_reporting() & $errno)) {
                // respect error_reporting() level
                // libraries used in custom components may emit notices that cannot be fixed
                return false;
            }

            throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
        });
    }
}

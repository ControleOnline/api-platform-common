<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\PeopleDomain;
use ControleOnline\Service\DatabaseSwitchService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Adds a domain alias to an existing tenant (api-platform-common#151).
 *
 *  - Central registry: a `tenancies` row for the host with the `server_id` (database) of --source. Idempotent;
 *    a host already registered for another database is refused.
 *  - Tenant database, with --like: a `people_domain` for the host copied from an existing one (company, theme,
 *    type), so a shop alias opens the same shop.
 *
 * The registry is written through the default (registry) connection; when that credential is read only, set
 * TENANCY_REGISTRY_DATABASE_URL with a credential allowed to write `tenancies`.
 *
 *   tenant:domain:add --host=www.example.com --source=erp.example.com --like=loja.example.com --dry-run
 */
#[AsCommand(name: 'tenant:domain:add', description: 'Cadastra um apelido de domínio para um tenant existente (registro central e, com --like, o domínio da loja).')]
class TenantDomainAddCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DatabaseSwitchService $databaseSwitchService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('host', null, InputOption::VALUE_REQUIRED, 'Host novo (apelido)')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Host já cadastrado do mesmo tenant')
            ->addOption('like', null, InputOption::VALUE_REQUIRED, 'Domínio (people_domain) a copiar na base do tenant, ex.: a loja')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que faria');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $host = self::normalizeHost((string) $input->getOption('host'));
        $source = self::normalizeHost((string) $input->getOption('source'));
        $like = self::normalizeHost((string) $input->getOption('like'));
        $dryRun = (bool) $input->getOption('dry-run');
        $tag = sprintf('[tenant:domain:add] host=%s', $host ?? '-');

        if ($host === null || $source === null) {
            $output->writeln($tag . ' | --host e --source são obrigatórios (hostnames válidos)');

            return Command::FAILURE;
        }

        $this->databaseSwitchService->switchBackToOriginalDatabase();
        $registry = $this->registryConnection();
        $serverId = $registry->fetchOne('SELECT server_id FROM tenancies WHERE app_host = :h', ['h' => $source]);
        if ($serverId === false || $serverId === null) {
            $output->writeln(sprintf('%s | source %s não está no registro', $tag, $source));

            return Command::FAILURE;
        }
        $current = $registry->fetchAssociative('SELECT id, server_id FROM tenancies WHERE app_host = :h', ['h' => $host]);
        if ($current !== false && (string) $current['server_id'] !== (string) $serverId) {
            $output->writeln(sprintf('%s | já cadastrado para outra base (server_id=%s); nada alterado', $tag, $current['server_id']));

            return Command::FAILURE;
        }

        if ($current !== false) {
            $output->writeln(sprintf('%s | registro: já é apelido de server_id=%s', $tag, $serverId));
        } elseif ($dryRun) {
            $output->writeln(sprintf('%s | registro: dry-run, inseriria apelido de server_id=%s', $tag, $serverId));
        } else {
            try {
                $registry->executeStatement(
                    "INSERT INTO tenancies (server_id, app_host, installation_status) VALUES (:s, :h, 'installed')",
                    ['s' => (int) $serverId, 'h' => $host]
                );
            } catch (\Throwable $exception) {
                $output->writeln(sprintf(
                    '%s | registro: sem permissão de escrita (%s). Configure TENANCY_REGISTRY_DATABASE_URL com uma credencial que grave em tenancies.',
                    $tag,
                    $exception::class
                ));

                return Command::FAILURE;
            }
            $output->writeln(sprintf('%s | registro: apelido de server_id=%s inserido', $tag, $serverId));
        }

        if ($like === null) {
            return Command::SUCCESS;
        }

        $this->databaseSwitchService->switchDatabaseByDomain($source);
        try {
            $repository = $this->entityManager->getRepository(PeopleDomain::class);
            if ($repository->findOneBy(['domain' => $host]) instanceof PeopleDomain) {
                $output->writeln($tag . ' | loja: people_domain já existe');

                return Command::SUCCESS;
            }
            $model = $repository->findOneBy(['domain' => $like]);
            if (!$model instanceof PeopleDomain) {
                $output->writeln(sprintf('%s | loja: %s não existe na base do tenant', $tag, $like));

                return Command::FAILURE;
            }
            $output->writeln(sprintf(
                '%s | loja: %s people_domain copiando %s (empresa %s, tipo %s/%s)',
                $tag,
                $dryRun ? 'dry-run, criaria' : 'criando',
                $like,
                $model->getPeople()?->getId() ?? '-',
                $model->getDomainType(),
                $model->getAppType()
            ));
            if (!$dryRun) {
                $domain = new PeopleDomain();
                $domain->setDomain($host);
                $domain->setPeople($model->getPeople());
                $domain->setTheme($model->getTheme());
                $domain->setDomainType($model->getDomainType());
                $domain->setAppType($model->getAppType());
                $domain->setApiPeopleDomain($model->getApiPeopleDomain());
                $this->entityManager->persist($domain);
                $this->entityManager->flush();
            }
        } finally {
            $this->databaseSwitchService->switchBackToOriginalDatabase();
        }

        return Command::SUCCESS;
    }

    private function registryConnection(): Connection
    {
        $url = trim((string) ($_ENV['TENANCY_REGISTRY_DATABASE_URL'] ?? $_SERVER['TENANCY_REGISTRY_DATABASE_URL'] ?? ''));
        if ($url === '') {
            return $this->entityManager->getConnection();
        }

        return DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql']))->parse($url));
    }

    public static function normalizeHost(string $host): ?string
    {
        $host = strtolower(trim($host));

        return preg_match('/^(?=.{3,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host) === 1 ? $host : null;
    }
}

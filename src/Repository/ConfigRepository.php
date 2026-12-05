<?php

namespace ControleOnline\Repository;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\People;
use ControleOnline\Library\Utils\ConfigContext;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method Config|null find($id, $lockMode = null, $lockVersion = null)
 * @method Config|null findOneBy(array $criteria, array $orderBy = null)
 * @method Config[]    findAll()
 * @method Config[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ConfigRepository extends ServiceEntityRepository
{
  public function __construct(ManagerRegistry $registry)
  {
    parent::__construct($registry, Config::class);
  }

  public function updatePeopleConfigKey(People $people, string $key, string $value): void
  {
    try {
      $params = [];

      $this->getEntityManager()->getConnection()
        ->executeQuery('START TRANSACTION', $params);

      $rawSQL = <<<SQL
          UPDATE config
            SET configValue = :value
          WHERE people_id = :id AND configKey = :key
        SQL;

      $params = [
        'id'    => $people->getId(),
        'key'   => $key,
        'value' => $value,
      ];

      $this->getEntityManager()->getConnection()
        ->executeQuery($rawSQL, $params);

      $this->getEntityManager()->getConnection()
        ->executeQuery('COMMIT', $params);
    } catch (\Exception $e) {
      $this->getEntityManager()->getConnection()
        ->executeQuery('ROLLBACK', $params);

      throw new \Exception($e->getMessage());
    }
  }

  /**
   * Configs of a context (app-community#1800). Rows written before config.context existed
   * (context NULL) are still matched by the legacy "<context>-" key prefix, so nothing breaks
   * while tenants are being migrated/backfilled.
   *
   * @return Config[]
   */
  public function getConfigsByContext(People $people, string $context): array
  {
    $context = ConfigContext::normalize($context);
    if ($context === null)
      return [];

    $queryBuilder = $this->createQueryBuilder('a');

    return $queryBuilder
      ->andWhere('a.people = :people')
      ->andWhere($queryBuilder->expr()->orX(
        'a.context = :context',
        $queryBuilder->expr()->andX(
          'a.context IS NULL',
          'a.configKey LIKE :legacy_prefix'
        )
      ))
      ->setParameter('people', $people)
      ->setParameter('context', $context)
      ->setParameter('legacy_prefix', ConfigContext::legacyKeyPattern($context))
      ->getQuery()
      ->getResult();
  }

  /**
   * configKey => configValue map of a context, or null when the context has no configs.
   */
  public function getKeyValuesByPeople(People $people, string $key): ?array
  {
    return self::toKeyValues($this->getConfigsByContext($people, $key));
  }

  public function getItauConfigByPeople(People $people): ?array
  {

    $config = $this->getEntityManager()->getRepository(Config::class)->findOneBy([
      'people' => $people,
      'configKey' => 'payment_type'
    ]);


    if (empty($config) || $config->getConfigValue() != 'itau')
      return null;

    return $this->getKeyValuesByPeople($people, ConfigContext::ITAU_SHOPLINE);
  }

  public function getMauticConfigByPeople(People $people): ?array
  {
    return $this->getKeyValuesByPeople($people, ConfigContext::MAUTIC);
  }

  /**
   * @param Config[] $result
   */
  public static function toKeyValues(array $result): ?array
  {
    if (empty($result))
      return null;

    $configs = [];

    foreach ($result as $config) {
      $configs[$config->getConfigKey()] = $config->getConfigValue();
    }

    return $configs;
  }
}

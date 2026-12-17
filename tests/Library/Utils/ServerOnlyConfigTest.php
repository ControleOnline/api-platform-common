<?php

namespace ControleOnline\Common\Tests\Library\Utils;

use ControleOnline\Entity\Config;
use ControleOnline\Library\Utils\ServerOnlyConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;

final class ServerOnlyConfigTest extends TestCase
{
    public static function keys(): array
    {
        return [
            ['mercado-livre-access-token', true],
            ['mercado-livre-refresh-token', true],
            ['mercado_livre_app_secret', true],
            ['mercadolivre_app_secret', true],
            ['OAUTH_MERCADO_LIVRE_CLIENT_SECRET', true],
            ['OAUTH_SHOPEE_PARTNER_KEY', true],
            ['shopee-refresh-token', true],
            ['amazon-sp-access-token', true],
            ['whatsapp-cloud-app-secret', true],
            ['receita-federal-certificate-password', true],
            ['shopee-access-token-expires-at', false],
            ['mercado-livre-fees', false],
            ['OAUTH_MERCADO_LIVRE_CLIENT_ID', false],
            ['shop-google-maps-api-key', false],
            ['receita-federal-certificate-file', false],
            ['', false],
        ];
    }

    #[DataProvider('keys')]
    public function testOnlyServerCredentialsMatch(string $key, bool $expected): void
    {
        self::assertSame($expected, ServerOnlyConfig::matches($key));
    }

    public function testReadGroupReturnsTheMarkerAndServerKeepsTheValue(): void
    {
        $config = (new Config())->setConfigKey('mercado-livre-access-token');
        $config->setConfigValue('stored-value');

        self::assertSame(ServerOnlyConfig::MASK, $this->read($config)['configValue']);
        self::assertSame('stored-value', $config->getConfigValue());
    }

    public function testOtherConfigsAreReturnedAsTheyAre(): void
    {
        $config = (new Config())->setConfigKey('mercado-livre-fees');
        $config->setConfigValue('{"a":1}');

        self::assertSame('{"a":1}', $this->read($config)['configValue']);
    }

    public function testSavingTheMarkerKeepsTheStoredValue(): void
    {
        $config = (new Config())->setConfigKey('receita-federal-certificate-password');
        $config->setConfigValue('stored-value');
        $config->setConfigValue(ServerOnlyConfig::MASK);
        self::assertSame('stored-value', $config->getConfigValue());
        $config->setConfigValue('new-value');
        self::assertSame('new-value', $config->getConfigValue());
    }

    private function read(Config $config): array
    {
        $metadata = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($metadata, new MetadataAwareNameConverter($metadata));

        return (array) $normalizer->normalize($config, null, ['groups' => ['config:read']]);
    }
}

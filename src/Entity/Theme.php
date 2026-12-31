<?php

namespace ControleOnline\Entity;

use Symfony\Component\Serializer\Attribute\Groups;

use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ControleOnline\Controller\GetThemeColorsAction;
use ControleOnline\Library\Theme\ScreenThemeKeys;

use ControleOnline\Repository\ThemeRepository;
use Doctrine\ORM\Mapping as ORM;

#[ApiResource(
    operations: [
        new Get(security: 'is_granted(\'ROLE_HUMAN\')'),
        new GetCollection(security: 'is_granted(\'ROLE_HUMAN\')'),
        new Post(security: 'is_granted(\'ROLE_HUMAN\')'),
        new Put(
            security: 'is_granted(\'ROLE_HUMAN\')',
            denormalizationContext: ['groups' => ['theme:write']]
        ),
        new GetCollection(
            security: 'is_granted(\'PUBLIC_ACCESS\')',
            uriTemplate: '/themes-colors.css',
            controller: GetThemeColorsAction::class
        ),
    ],
    formats: ['jsonld', 'json', 'html', 'jsonhal', 'csv' => ['text/csv'], 'css' => ['text/css']],
    normalizationContext: ['groups' => ['theme:read']],
    denormalizationContext: ['groups' => ['theme:write']]
)]
#[ApiFilter(filterClass: OrderFilter::class, properties: ['theme' => 'ASC'])]
#[ApiFilter(
    filterClass: SearchFilter::class,
    properties: [
        'theme' => 'partial',
        'state.uf' => 'exact'
    ]
)]
#[ORM\Table(name: 'theme')]

#[ORM\Entity(repositoryClass: ThemeRepository::class)]
class Theme
{
    #[ORM\Column(name: 'id', type: 'integer', nullable: false)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[Groups(['theme:read'])]
    private int $id = 0;

    #[ORM\Column(name: 'theme', type: 'string', length: 80, nullable: false)]
    #[Groups(['theme:read', 'theme:write'])]
    private string $theme = '';

    #[ORM\Column(name: 'background', type: 'integer', nullable: true)]
    #[Groups(['theme:read', 'theme:write'])]
    private ?int $background = null;

    #[ORM\Column(name: 'colors', type: 'json', nullable: false)]
    #[Groups(['theme:read', 'theme:write'])]
    private array $colors = [];

    public function getId(): int
    {
        return $this->id;
    }

    public function setTheme(string $theme): self
    {
        $this->theme = $theme;
        return $this;
    }

    public function getTheme(): string
    {
        return strtoupper($this->theme);
    }

    public function getBackground(): ?int
    {
        return $this->background;
    }

    public function setBackground(?int $background): self
    {
        $this->background = $background;
        return $this;
    }

    public function getColors(bool $decode = false): mixed
    {
        // Rows not yet migrated may still hold per-screen keys; never expose them (app-community#1460).
        $colors = ScreenThemeKeys::strip($this->colors);
        return $decode ? (object) json_decode(json_encode($colors)) : $colors;
    }

    public function setColors(array $colors): self
    {
        // Per-screen overrides are not part of the theme model anymore (app-community#1460).
        $this->colors = ScreenThemeKeys::strip($colors);
        return $this;
    }

    public function addColors(string $key, mixed $value): self
    {
        if (ScreenThemeKeys::isScreenKey($key)) {
            return $this;
        }
        $colors = $this->getColors(true);
        $colors->$key = $value;
        $this->colors = ScreenThemeKeys::strip((array) $colors);
        return $this;
    }
}

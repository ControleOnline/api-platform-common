<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Address;
use ControleOnline\Entity\Cep;
use ControleOnline\Entity\City;
use ControleOnline\Entity\Country;
use ControleOnline\Entity\District;
use ControleOnline\Entity\People;
use ControleOnline\Entity\State;
use ControleOnline\Entity\Street;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use DateTime;
use Exception;

class AddressService
{


  public function __construct(
    private EntityManagerInterface $manager,
    private PeopleService $peopleService,
    private AuthorizationCheckerInterface $authorizationChecker,
  ) {}

  /**
   * Align with Phone/Email: ROLE_HUMAN sees all (extension may still scope via people filter);
   * ROLE_CLIENT (POS/self-service) only sees addresses of the authenticated person.
   * app-community#830 — profile addresses Access Denied on Cielo POS.
   */
  public function securityFilter(
    QueryBuilder $queryBuilder,
    $resourceClass = null,
    $applyTo = null,
    $rootAlias = null
  ): void {
    if ($this->authorizationChecker->isGranted('ROLE_HUMAN')) {
      return;
    }

    $people = $this->peopleService->getMyPeople();
    if (!$people || !$rootAlias) {
      $queryBuilder->andWhere('1 = 0');
      return;
    }

    $queryBuilder->andWhere(sprintf('%s.people = :addressSecurityPeople', $rootAlias));
    $queryBuilder->setParameter('addressSecurityPeople', $people);
  }

  public function discoveryAddress(
    string|int $postalCode,
    int|string|null $streetNumber,
    string $streetName,
    string $district,
    string $city,
    string $uf,
    string $countryCode,
    ?People $people = null,
    ?string $complement = null,
    ?float $latitude = null,
    ?float $longitude = null,
    ?string $nickName = 'Default',
  ): Address {
    $streetNumberPayload = $this->normalizeStreetNumberPayload($streetNumber, $complement);
    $streetNumber = $streetNumberPayload['number'];
    $complement = $streetNumberPayload['complement'];

    $postalCodeValue = trim((string) $postalCode);
    $cep = ($postalCodeValue !== '' && $postalCodeValue !== '0')
      ? $this->discoveryCep($postalCodeValue)
      : null;
    $country = ($countryCode) ? $this->getCountry($countryCode) : null;
    $state = ($uf && $country) ? $this->discoveryState($country, $uf) : null;
    $city = ($city && $state) ? $this->discoveryCity($state, $city) : null;
    $district = ($district && $city) ? $this->discoveryDistrict($city, $district) : null;
    $street = ($streetName && $cep && $district) ? $this->discoveryStreet($cep, $district, $streetName) : null;

    $address =  $this->manager->getRepository(Address::class)->findOneBy([
      'people' => $people,
      'street' => $street,
      'number' => $streetNumber,
      'complement' => $complement
    ]);

    if (!$address) {
      $address = new Address();
      $address->setNumber($streetNumber);
      $address->setNickname($nickName);
      $address->setComplement($complement !== null ? mb_strtoupper($complement, 'UTF-8') : null);
      $address->setStreet($street);
      $address->setPeople($people);
    }
    if ($latitude !== null) $address->setLatitude($latitude);
    if ($longitude !== null) $address->setLongitude($longitude);


    $this->manager->persist($address);
    $this->manager->flush();

    return  $address;
  }

  private function normalizeStreetNumberPayload(int|string|null $streetNumber, ?string $complement): array
  {
    $rawStreetNumber = trim((string) $streetNumber);

    if ($rawStreetNumber === '') {
      return [
        'number' => null,
        'complement' => $complement
      ];
    }

    if (ctype_digit($rawStreetNumber)) {
      return [
        'number' => (int) $rawStreetNumber,
        'complement' => $complement
      ];
    }

    return [
      'number' => null,
      'complement' => $this->mergeStreetNumberIntoComplement($rawStreetNumber, $complement)
    ];
  }

  private function mergeStreetNumberIntoComplement(string $streetNumber, ?string $complement): string
  {
    $complement = trim((string) $complement);

    if ($complement === '') {
      return $streetNumber;
    }

    if (stripos($complement, $streetNumber) !== false) {
      return $complement;
    }

    return trim(sprintf('%s %s', $streetNumber, $complement));
  }



  public function discoveryCep(string $postalCode): Cep
  {
    $cep = $this->manager->getRepository(Cep::class)->findOneBy(['cep' => $postalCode]);

    if (!$cep) {
      $cep = new Cep();
      $cep->setCep($postalCode);
      $this->manager->persist($cep);
      $this->manager->flush();
    }

    return $cep;
  }
  public function discoveryStreet(Cep $cep, District $district, string $streetName): Street
  {
    $search = [
      'cep' => $cep,
      'district' => $district,
      'street' => $streetName
    ];
    $street =  $this->manager->getRepository(Street::class)->findOneBy($search)
      // The table allows one street per district (key street_2), whatever its CEP.
      ?? $this->manager->getRepository(Street::class)->findOneBy(['district' => $district, 'street' => $streetName]);

    if (!$street) {
      $street = new Street();
      $street->setCep($cep);
      $street->setDistrict($district);
      $street->setStreet($streetName);
      $this->manager->persist($street);
      $this->manager->flush();
    }
    return  $street;
  }

  public function discoveryDistrict(City $city, string $districtName): District
  {
    $search = [
      'city' => $city
    ];

    $search['district'] = $districtName;

    $district =  $this->manager->getRepository(District::class)->findOneBy($search);

    if (!$district) {
      $district = new District();
      $district->setCity($city);
      $district->setDistrict($districtName);
      $this->manager->persist($district);
      $this->manager->flush();
    }
    return  $district;
  }
  public function discoveryCity(State $state, ?string $cityName = null, ?string $cod_ibge = null): City
  {
    if (!$cityName && !$cod_ibge)
      throw new Exception("Need a param to search city", 404);

    $search = [
      'state' => $state
    ];
    if ($state)
      $search['city'] = $cityName;
    if ($cod_ibge)
      $search['cod_ibge'] = $cod_ibge;

    $city =  $this->manager->getRepository(City::class)->findOneBy($search);

    if (!$city) {
      $city = new City();
      $city->setCity($cityName);
      $city->setState($state);
      $city->setIbge($cod_ibge);
      $this->manager->persist($city);
      $this->manager->flush();
    }
    return  $city;
  }
  public function discoveryState(Country $country, ?string $uf = null, ?string $stateName = null, ?string $cod_ibge = null): State
  {
    if (!$uf && !$stateName && !$cod_ibge)
      throw new Exception("Need a param to search state", 404);

    $search = [
      'country' => $country
    ];
    if ($stateName)
      $search['state'] = $stateName;
    if ($cod_ibge)
      $search['cod_ibge'] = $cod_ibge;
    if ($uf)
      $search['uf'] = $uf;

    $state = $this->manager->getRepository(State::class)->findOneBy($search);


    if (!$state) {
      $state = new State();
      $state->setState($stateName);
      $state->setIbge($cod_ibge);
      $state->setUf($uf);
      $state->setCountry($country);
      $this->manager->persist($state);
      $this->manager->flush();
    }
    return  $state;
  }

  public function getCountry(string $countryCode): Country
  {
    $code = strtoupper(trim($countryCode));
    $aliases = [
      'BRASIL' => 'BR',
      'BRAZIL' => 'BR',
      'BRA' => 'BR',
    ];
    if (isset($aliases[$code])) {
      $code = $aliases[$code];
    } elseif (strlen($code) > 2 && isset($aliases[strtoupper($countryCode)])) {
      $code = $aliases[strtoupper($countryCode)];
    }
    // also try original name match
    $country = $this->manager->getRepository(Country::class)->findOneBy(['countrycode' => $code]);
    if (!$country) {
      $country = $this->manager->getRepository(Country::class)->findOneBy(['countrycode' => strtoupper(trim($countryCode))]);
    }
    if (!$country) {
      $country = $this->manager->getRepository(Country::class)->findOneBy(['countryname' => $countryCode]);
    }
    if (!$country) {
      throw new Exception(sprintf('Country not found for code/name: %s', $countryCode));
    }
    return $country;
  }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\DataFixtures\TipoEntidadCargoFixtures;
use App\Entity\CargoMaster;
use App\Entity\TipoEntidad;
use App\Entity\TipoEntidadCargo;
use Doctrine\Common\DataFixtures\ReferenceRepository;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use PHPUnit\Framework\TestCase;

final class TipoEntidadCargoFixturesTest extends TestCase
{
    public function testFallaOnlyActivatesAllowedCargosAndPreservesOtherTypes(): void
    {
        $falla = (new TipoEntidad())->setCodigo('falla');
        $comparsa = (new TipoEntidad())->setCodigo('comparsa');
        $presidente = (new CargoMaster())->setCodigo('PRESIDENTE');
        $abanderado = (new CargoMaster())->setCodigo('ABANDERADO_INFANTIL');
        $capitan = (new CargoMaster())->setCodigo('CAPITAN');
        $invalidoExistente = (new TipoEntidadCargo())
            ->setTipoEntidad($falla)
            ->setCargoMaster($capitan)
            ->setActivo(true);

        $tipos = $this->createMock(ObjectRepository::class);
        $tipos->method('findAll')->willReturn([$falla, $comparsa]);
        $cargos = $this->createMock(ObjectRepository::class);
        $cargos->method('findAll')->willReturn([$presidente, $abanderado, $capitan]);
        $relaciones = $this->createMock(ObjectRepository::class);
        $relaciones->method('findOneBy')->willReturnCallback(
            static fn (array $criteria) => $criteria['tipoEntidad'] === $falla && $criteria['cargoMaster'] === $capitan
                ? $invalidoExistente
                : null
        );

        $persisted = [];
        $manager = $this->createMock(ObjectManager::class);
        $manager->method('getRepository')->willReturnCallback(
            static fn (string $class) => match ($class) {
                TipoEntidad::class => $tipos,
                CargoMaster::class => $cargos,
                TipoEntidadCargo::class => $relaciones,
            }
        );
        $manager->method('persist')->willReturnCallback(
            static function (object $entity) use (&$persisted): void {
                $persisted[] = $entity;
            }
        );
        $manager->expects(self::once())->method('flush');

        $fixture = new TipoEntidadCargoFixtures();
        $fixture->setReferenceRepository($this->createMock(ReferenceRepository::class));
        $fixture->load($manager);

        self::assertFalse($invalidoExistente->isActivo());
        $fallaCargos = array_values(array_map(
            static fn (TipoEntidadCargo $relacion) => $relacion->getCargoMaster()->getCodigo(),
            array_filter($persisted, static fn (TipoEntidadCargo $relacion) => $relacion->getTipoEntidad() === $falla)
        ));
        self::assertSame(['PRESIDENTE', 'ABANDERADO_INFANTIL'], $fallaCargos);
        self::assertCount(3, array_filter(
            $persisted,
            static fn (TipoEntidadCargo $relacion) => $relacion->getTipoEntidad() === $comparsa
        ));
    }
}

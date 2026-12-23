<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\ORM\QueryBuilder;

final class PaymentMemberSearch
{
    /** La consulta debe incluir el socio con el alias u. */
    public static function apply(QueryBuilder $qb, string $search): void
    {
        $search = trim($search);
        if ($search !== '') {
            $pattern = '%' . strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $matches = $qb->expr()->orX(
                "LOWER(u.nombreCompleto) LIKE :search ESCAPE '!'",
                "LOWER(u.nombre) LIKE :search ESCAPE '!'",
                "LOWER(u.apellidos) LIKE :search ESCAPE '!'",
                "LOWER(u.email) LIKE :search ESCAPE '!'",
                "u.telefono LIKE :search ESCAPE '!'",
            );
            if (preg_match('/^[+0-9().\s-]+$/', $search)) {
                $digits = preg_replace('/\D/', '', $search);
                if ($digits !== '' && $digits !== $search) {
                    $matches->add('u.telefono LIKE :phone');
                    $qb->setParameter('phone', '%' . $digits . '%');
                }
            }
            $qb->andWhere($matches)->setParameter('search', $pattern);
        }
    }
}

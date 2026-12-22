<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Fixtures\Database\OrmBank;

use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

/**
 * Synthetic model used to verify native Osumi Framework ORM
 * behavior against a plural MariaDB table.
 */
final class OrmBankRecord extends OModel {
    #[OPK(type: OField::NUMBER, incr: true, comment: 'Identificador del registro sintético.')]
    public ?int $id = null;

    #[OField(
        type: OField::TEXT,
        nullable: false,
        max: 64,
        comment: 'Etiqueta utilizada en las pruebas de persistencia.',
    )]
    public ?string $label = null;

    #[OCreatedAt(comment: 'Fecha y hora UTC de creación del registro.')]
    public ?string $created_at = null;

    #[OUpdatedAt(comment: 'Fecha y hora UTC de la última modificación del registro.')]
    public ?string $updated_at = null;

    /**
     * Resolve the explicit plural table name.
     *
     * @return string Physical database table name.
     */
    protected static function getTableName(): string {
        return 'orm_bank_records';
    }
}

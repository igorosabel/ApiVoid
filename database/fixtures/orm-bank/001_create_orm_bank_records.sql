CREATE TABLE orm_bank_records (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT
        COMMENT 'Identificador del registro sintético.',

    label VARCHAR(64) NOT NULL
        COMMENT 'Etiqueta utilizada en las pruebas de persistencia.',

    created_at DATETIME(3) NOT NULL
        COMMENT 'Fecha y hora UTC de creación del registro.',

    updated_at DATETIME(3) NOT NULL
        COMMENT 'Fecha y hora UTC de la última modificación del registro.',

    PRIMARY KEY (id)
)
ENGINE = InnoDB
DEFAULT CHARACTER SET = utf8mb4
COLLATE = utf8mb4_uca1400_ai_ci
COMMENT = 'Registros sintéticos del banco de validación ORM.';

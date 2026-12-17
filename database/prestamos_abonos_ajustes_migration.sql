-- Apply once to an existing loans database before deploying the updated module.
-- This schema migration does not create accounts or modify loan/payment amounts.
SET XACT_ABORT ON;

BEGIN TRY
    BEGIN TRANSACTION;

    IF COL_LENGTH('dbo.prestamos', 'modalidad') IS NOT NULL
        OR OBJECT_ID(N'dbo.prestamos_ajustes_capital', N'U') IS NOT NULL
        THROW 51000, 'Migration already applied or schema needs review.', 1;

    ALTER TABLE dbo.prestamos DROP CONSTRAINT CK_prestamos_cuota_mensual;
    ALTER TABLE dbo.prestamos ALTER COLUMN cuota_mensual decimal(19,2) NULL;
    ALTER TABLE dbo.prestamos ALTER COLUMN fecha_primer_vencimiento date NULL;
    ALTER TABLE dbo.prestamos ADD modalidad varchar(20) NOT NULL
        CONSTRAINT DF_prestamos_modalidad DEFAULT ('cuota_fija') WITH VALUES;
    EXEC(N'ALTER TABLE dbo.prestamos ADD CONSTRAINT CK_prestamos_modalidad CHECK (
        (modalidad = ''cuota_fija'' AND cuota_mensual IS NOT NULL
            AND cuota_mensual > 0 AND fecha_primer_vencimiento IS NOT NULL)
        OR (modalidad = ''abono_libre'' AND cuota_mensual IS NULL
            AND fecha_primer_vencimiento IS NULL AND tasa_mensual_puntos_base = 0)
    )');
    DROP INDEX IX_prestamos_pagos_prestamo_fecha ON dbo.prestamos_pagos;
    ALTER TABLE dbo.prestamos_pagos ALTER COLUMN fecha_vencimiento date NULL;
    CREATE INDEX IX_prestamos_pagos_prestamo_fecha
        ON dbo.prestamos_pagos (id_prestamo, fecha_vencimiento);

    CREATE TABLE dbo.prestamos_ajustes_capital (
        id_ajuste int IDENTITY(1,1) NOT NULL PRIMARY KEY,
        id_prestamo int NOT NULL,
        monto decimal(19,2) NOT NULL,
        fecha_desembolso date NOT NULL,
        aplicado_despues_cuota int NOT NULL,
        fecha_registro datetime2(0) NOT NULL DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT FK_prestamos_ajustes_prestamo FOREIGN KEY (id_prestamo)
            REFERENCES dbo.prestamos (id_prestamo),
        CONSTRAINT CK_prestamos_ajustes_monto CHECK (monto > 0),
        CONSTRAINT CK_prestamos_ajustes_cuota CHECK (aplicado_despues_cuota >= 0)
    );

    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF XACT_STATE() <> 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;

-- Additive schema for the loans module in the existing Azure SQL database.
-- Run once after confirming that none of these five module tables already exist.
-- This does not alter PedidosRay tables or copy local user/payment records.

SET XACT_ABORT ON;

BEGIN TRY
    BEGIN TRANSACTION;

    IF OBJECT_ID(N'dbo.prestamos_usuarios', N'U') IS NOT NULL
        OR OBJECT_ID(N'dbo.prestamos_prestatarios', N'U') IS NOT NULL
        OR OBJECT_ID(N'dbo.prestamos', N'U') IS NOT NULL
        OR OBJECT_ID(N'dbo.prestamos_pagos', N'U') IS NOT NULL
        OR OBJECT_ID(N'dbo.prestamos_comprobantes', N'U') IS NOT NULL
    BEGIN
        THROW 51000, 'One or more loans module tables already exist. Review the Azure database before applying this script.', 1;
    END;

    CREATE TABLE dbo.prestamos_usuarios (
        id_usuario int IDENTITY(1,1) NOT NULL,
        usuario nvarchar(250) COLLATE Latin1_General_100_CI_AI_SC NOT NULL,
        password_hash varchar(255) NOT NULL,
        rol varchar(20) NOT NULL,
        activo bit NOT NULL CONSTRAINT DF_prestamos_usuarios_activo DEFAULT (1),
        debe_cambiar_clave bit NOT NULL CONSTRAINT DF_prestamos_usuarios_cambio_clave DEFAULT (0),
        fecha_creacion datetime2(0) NOT NULL CONSTRAINT DF_prestamos_usuarios_fecha_creacion DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_prestamos_usuarios PRIMARY KEY (id_usuario),
        CONSTRAINT UQ_prestamos_usuarios_usuario UNIQUE (usuario),
        CONSTRAINT CK_prestamos_usuarios_rol CHECK (rol IN ('admin', 'prestatario'))
    );

    CREATE TABLE dbo.prestamos_prestatarios (
        id_prestatario int IDENTITY(1,1) NOT NULL,
        id_usuario int NOT NULL,
        nombre nvarchar(250) COLLATE Latin1_General_100_CI_AI_SC NOT NULL,
        fecha_creacion datetime2(0) NOT NULL CONSTRAINT DF_prestamos_prestatarios_fecha_creacion DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_prestamos_prestatarios PRIMARY KEY (id_prestatario),
        CONSTRAINT UQ_prestamos_prestatarios_usuario UNIQUE (id_usuario),
        CONSTRAINT FK_prestamos_prestatarios_usuario FOREIGN KEY (id_usuario)
            REFERENCES dbo.prestamos_usuarios (id_usuario)
    );

    CREATE TABLE dbo.prestamos (
        id_prestamo int IDENTITY(1,1) NOT NULL,
        id_prestatario int NOT NULL,
        capital_original decimal(19,2) NOT NULL,
        tasa_mensual_puntos_base smallint NOT NULL,
        cuota_mensual decimal(19,2) NOT NULL,
        fecha_primer_vencimiento date NOT NULL,
        activo bit NOT NULL CONSTRAINT DF_prestamos_activo DEFAULT (1),
        creado_por int NOT NULL,
        fecha_creacion datetime2(0) NOT NULL CONSTRAINT DF_prestamos_fecha_creacion DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_prestamos PRIMARY KEY (id_prestamo),
        CONSTRAINT FK_prestamos_prestatario FOREIGN KEY (id_prestatario)
            REFERENCES dbo.prestamos_prestatarios (id_prestatario),
        CONSTRAINT FK_prestamos_creado_por FOREIGN KEY (creado_por)
            REFERENCES dbo.prestamos_usuarios (id_usuario),
        CONSTRAINT CK_prestamos_capital_original CHECK (capital_original > 0),
        CONSTRAINT CK_prestamos_tasa_mensual CHECK (tasa_mensual_puntos_base >= 0),
        CONSTRAINT CK_prestamos_cuota_mensual CHECK (cuota_mensual > 0)
    );

    CREATE UNIQUE INDEX UX_prestamos_un_activo_por_prestatario
        ON dbo.prestamos (id_prestatario)
        WHERE activo = 1;

    CREATE TABLE dbo.prestamos_pagos (
        id_pago int IDENTITY(1,1) NOT NULL,
        id_prestamo int NOT NULL,
        numero_cuota int NOT NULL,
        fecha_vencimiento date NOT NULL,
        fecha_pago date NOT NULL,
        monto_pagado decimal(19,2) NOT NULL,
        interes_aplicado decimal(19,2) NOT NULL,
        abono_capital decimal(19,2) NOT NULL,
        saldo_capital_despues decimal(19,2) NOT NULL,
        registrado_por int NOT NULL,
        fecha_registro datetime2(0) NOT NULL CONSTRAINT DF_prestamos_pagos_fecha_registro DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_prestamos_pagos PRIMARY KEY (id_pago),
        CONSTRAINT UQ_prestamos_pagos_cuota UNIQUE (id_prestamo, numero_cuota),
        CONSTRAINT FK_prestamos_pagos_prestamo FOREIGN KEY (id_prestamo)
            REFERENCES dbo.prestamos (id_prestamo),
        CONSTRAINT FK_prestamos_pagos_registrado_por FOREIGN KEY (registrado_por)
            REFERENCES dbo.prestamos_usuarios (id_usuario),
        CONSTRAINT CK_prestamos_pagos_numero_cuota CHECK (numero_cuota > 0),
        CONSTRAINT CK_prestamos_pagos_montos CHECK (
            monto_pagado > 0
            AND interes_aplicado >= 0
            AND abono_capital >= 0
            AND saldo_capital_despues >= 0
            AND monto_pagado = interes_aplicado + abono_capital
        )
    );

    CREATE TABLE dbo.prestamos_comprobantes (
        id_comprobante int IDENTITY(1,1) NOT NULL,
        id_pago int NOT NULL,
        clave_almacenamiento nvarchar(400) COLLATE Latin1_General_100_CI_AI_SC NOT NULL,
        nombre_archivo nvarchar(255) NOT NULL,
        tipo_contenido varchar(100) NOT NULL,
        tamano_bytes bigint NOT NULL,
        cargado_por int NOT NULL,
        fecha_carga datetime2(0) NOT NULL CONSTRAINT DF_prestamos_comprobantes_fecha_carga DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_prestamos_comprobantes PRIMARY KEY (id_comprobante),
        CONSTRAINT UQ_prestamos_comprobantes_clave UNIQUE (clave_almacenamiento),
        CONSTRAINT FK_prestamos_comprobantes_pago FOREIGN KEY (id_pago)
            REFERENCES dbo.prestamos_pagos (id_pago),
        CONSTRAINT FK_prestamos_comprobantes_cargado_por FOREIGN KEY (cargado_por)
            REFERENCES dbo.prestamos_usuarios (id_usuario),
        CONSTRAINT CK_prestamos_comprobantes_tamano CHECK (tamano_bytes > 0)
    );

    CREATE INDEX IX_prestamos_pagos_prestamo_fecha
        ON dbo.prestamos_pagos (id_prestamo, fecha_vencimiento);

    CREATE INDEX IX_prestamos_comprobantes_pago
        ON dbo.prestamos_comprobantes (id_pago);

    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF XACT_STATE() <> 0
        ROLLBACK TRANSACTION;
    THROW;
END CATCH;

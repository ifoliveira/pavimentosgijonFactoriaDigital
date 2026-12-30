# pavimentosgijon
Web App Pavimentos Gijón

## Histórico de facturación

La conexión operativa sigue siendo `DATABASE_URL`. Para habilitar la consulta
de facturación anterior a 2027, configura además:

```dotenv
DATABASE_HISTORICO_URL="mysql://usuario:clave@host:3306/erp_produccion?serverVersion=10.11.19-MariaDB&charset=utf8mb4"
```

El menú `Histórico de facturación` usa una conexión DBAL independiente y solo
ejecuta consultas `SELECT`. Las rutas históricas son independientes de las
rutas operativas, no hidratan entidades ORM ni participan en indicadores,
cobros o migraciones. Los tickets legacy conservados en `cestas` también se
incluyen cuando no están ya representados en `documento`.

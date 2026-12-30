<?php

namespace App\Repository;

use App\Service\Historico\HistoricoDocumento;
use App\Service\Historico\HistoricoLinea;
use Doctrine\DBAL\Connection;

/**
 * Acceso de solo lectura al ejercicio anterior.
 *
 * No es un repositorio ORM a propósito: el histórico puede no tener exactamente
 * el mismo esquema que la base operativa y ningún resultado debe quedar
 * gestionado por el EntityManager principal.
 */
final class HistoricoDocumentoRepository
{
    private ?array $tables = null;
    private array $columns = [];

    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return HistoricoDocumento[] */
    public function search(array $filters = []): array
    {
        $documentos = $this->fetchDocumentos($filters);
        $documentos = array_merge($documentos, $this->fetchCestas($filters));

        usort($documentos, static function (HistoricoDocumento $a, HistoricoDocumento $b): int {
            return ($b->getFechaEmision()?->getTimestamp() ?? 0) <=> ($a->getFechaEmision()?->getTimestamp() ?? 0)
                ?: strcmp($b->getHistoricoId(), $a->getHistoricoId());
        });

        return $documentos;
    }

    public function find(string $origen, int $id): ?HistoricoDocumento
    {
        if (!in_array($origen, ['documento', 'cesta'], true) || $id < 1) {
            return null;
        }

        $rows = $origen === 'documento'
            ? $this->fetchDocumentos(['id' => $id])
            : $this->fetchCestas(['id' => $id]);

        if (!$rows) {
            return null;
        }

        $documento = $rows[0];
        return new HistoricoDocumento(
            $documento->getOrigen(),
            $documento->getId(),
            $documento->getTipoDocumento(),
            $documento->getSerie(),
            $documento->getNumero(),
            $documento->getFechaEmision(),
            $documento->getClienteNombre(),
            $documento->getClienteDni(),
            $documento->getClienteDireccion(),
            $documento->getBaseImponible(),
            $documento->getTotalIva(),
            $documento->getTotal(),
            $documento->getEstadoCobro(),
            $documento->getEstadoComercial(),
            $documento->getPdfOriginal(),
            $this->fetchLineas($origen, $id),
            $documento->getDocumentoRectificado(),
        );
    }

    /** @return HistoricoDocumento[] */
    private function fetchDocumentos(array $filters): array
    {
        if (!$this->hasTable('documento')) {
            return [];
        }

        $columns = $this->columns('documento');
        $select = [
            "'documento' AS origen",
            $this->column('d', $columns, 'id', 'id'),
            $this->column('d', $columns, 'tipo_documento', 'tipo_documento', "'factura'"),
            $this->column('d', $columns, 'serie', 'serie'),
            $this->column('d', $columns, 'numero', 'numero'),
            $this->column('d', $columns, 'fecha_emision', 'fecha_emision'),
            $this->column('c', $this->columns('clientes'), 'nombre_cl', 'cliente_nombre'),
            $this->column('c', $this->columns('clientes'), 'apellidos_cl', 'cliente_apellidos'),
            $this->column('c', $this->columns('clientes'), 'dni', 'cliente_dni'),
            $this->column('c', $this->columns('clientes'), 'direccion_cl', 'cliente_direccion'),
            $this->column('d', $columns, 'base_imponible', 'base_imponible', '0'),
            $this->column('d', $columns, 'total_iva', 'total_iva', '0'),
            $this->column('d', $columns, 'total', 'total', '0'),
            $this->column('d', $columns, 'estado_cobro', 'estado_cobro'),
            $this->column('d', $columns, 'estado_comercial', 'estado_comercial'),
            $this->column('d', $columns, 'documento_rectificado_id', 'documento_rectificado_id'),
            $this->column('legacy', $this->columns('cestas'), 'numticket_cs', 'pdf_original'),
        ];

        $joinCliente = $this->hasTable('clientes') && isset($columns['cliente_id']) && isset($this->columns('clientes')['id'])
            ? ' LEFT JOIN `clientes` c ON c.`id` = d.`cliente_id`'
            : '';
        $joinCesta = $this->hasTable('cestas')
            ? ' LEFT JOIN `cestas` legacy ON legacy.`id` = d.`origen_migracion_id` AND d.`origen_migracion` = \'cesta\''
            : '';

        [$where, $params] = $this->where($filters, 'd', $columns, 'documento');
        $sql = 'SELECT ' . implode(', ', $select)
            . ' FROM `documento` d' . $joinCliente . $joinCesta
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY d.`fecha_emision` DESC, d.`id` DESC';

        return array_map(fn (array $row): HistoricoDocumento => $this->fromRow($row), $this->connection->fetchAllAssociative($sql, $params));
    }

    /** @return HistoricoDocumento[] */
    private function fetchCestas(array $filters): array
    {
        if (!$this->hasTable('cestas')) {
            return [];
        }

        $columns = $this->columns('cestas');
        $presColumns = $this->columns('presupuestos');
        $clientColumns = $this->columns('clientes');
        $select = [
            "'cesta' AS origen",
            $this->column('c', $columns, 'id', 'id'),
            "'ticket' AS tipo_documento",
            'NULL AS serie',
            'NULL AS numero',
            $this->column('c', $columns, 'fecha_cs', 'fecha_emision'),
            $this->column('cl', $clientColumns, 'nombre_cl', 'cliente_nombre'),
            $this->column('cl', $clientColumns, 'apellidos_cl', 'cliente_apellidos'),
            $this->column('cl', $clientColumns, 'dni', 'cliente_dni'),
            $this->column('cl', $clientColumns, 'direccion_cl', 'cliente_direccion'),
            'NULL AS base_imponible',
            'NULL AS total_iva',
            $this->column('c', $columns, 'importe_tot_cs', 'total', '0'),
            "'legacy' AS estado_cobro",
            "'legacy' AS estado_comercial",
            'NULL AS documento_rectificado_id',
            $this->column('c', $columns, 'numticket_cs', 'pdf_original'),
            $this->column('c', $columns, 'tpv_numero_ticket_local', 'ticket_local'),
        ];

        $joins = '';
        if ($this->hasTable('presupuestos') && isset($columns['prespuesto_cs_id']) && isset($presColumns['id'])) {
            $joins .= ' LEFT JOIN `presupuestos` p ON p.`id` = c.`prespuesto_cs_id`';
            if ($this->hasTable('clientes') && isset($presColumns['cliente_pe_id']) && isset($clientColumns['id'])) {
                $joins .= ' LEFT JOIN `clientes` cl ON cl.`id` = p.`cliente_pe_id`';
            }
        }

        [$where, $params] = $this->where($filters, 'c', $columns, 'cesta');
        if ($this->hasTable('documento')) {
            $documentColumns = $this->columns('documento');
            $dedupe = [];
            if (isset($documentColumns['origen_migracion'], $documentColumns['origen_migracion_id'])) {
                $dedupe[] = "(md.`origen_migracion` = 'cesta' AND md.`origen_migracion_id` = c.`id`)";
            }
            if (isset($documentColumns['tpv_uuid'], $columns['tpv_uuid'])) {
                $dedupe[] = '(c.`tpv_uuid` IS NOT NULL AND md.`tpv_uuid` = c.`tpv_uuid`)';
            }
            if (isset($documentColumns['tpv_numero_ticket_local'], $columns['tpv_numero_ticket_local'])) {
                $dedupe[] = '(c.`tpv_numero_ticket_local` IS NOT NULL AND md.`tpv_numero_ticket_local` = c.`tpv_numero_ticket_local`)';
            }
            if ($dedupe) {
                $where[] = 'NOT EXISTS (SELECT 1 FROM `documento` md WHERE md.`tipo_documento` IN (\'ticket\', \'ticket_rectificativo\') AND (' . implode(' OR ', $dedupe) . '))';
            }
        }

        $sql = 'SELECT ' . implode(', ', $select)
            . ' FROM `cestas` c' . $joins
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY c.`fecha_cs` DESC, c.`id` DESC';

        return array_map(fn (array $row): HistoricoDocumento => $this->fromRow($row), $this->connection->fetchAllAssociative($sql, $params));
    }

    /** @return HistoricoLinea[] */
    private function fetchLineas(string $origen, int $id): array
    {
        $table = $origen === 'documento' ? 'documento_linea' : 'detallecesta';
        if (!$this->hasTable($table)) {
            return [];
        }

        $columns = $this->columns($table);
        $productColumns = $this->columns('productos');
        if ($origen === 'documento') {
            $select = [
                $this->column('l', $columns, 'descripcion', 'descripcion'),
                $this->column('l', $columns, 'cantidad', 'cantidad', '1'),
                $this->column('l', $columns, 'precio_unitario_con_iva', 'precio_unitario', $this->column('l', $columns, 'precio_unitario', 'precio_unitario_value', '0', false)),
                $this->column('l', $columns, 'descuento', 'descuento', '0'),
                $this->column('l', $columns, 'subtotal', 'subtotal', '0'),
                $this->column('l', $columns, 'total_iva', 'total_iva', '0'),
                (isset($columns['subtotal'], $columns['total_iva'])
                    ? 'COALESCE(l.`subtotal`, 0) + COALESCE(l.`total_iva`, 0)'
                    : '0') . ' AS total',
            ];
            $where = 'l.`documento_id` = :id';
        } else {
            $legacySubtotal = isset($columns['cantidad_dc'], $columns['pvp_dc'])
                ? 'COALESCE(l.`cantidad_dc`, 1) * COALESCE(l.`pvp_dc`, 0)'
                : '0';
            $legacyDescription = isset($columns['texto_dc']) ? 'l.`texto_dc`' : "''";
            if ($this->hasTable('productos') && isset($columns['producto_dc_id'], $productColumns['id'], $productColumns['descripcion_pd'])) {
                $legacyDescription = 'COALESCE(' . $legacyDescription . ', p.`descripcion_pd`, \'\')';
            }
            $select = [
                $legacyDescription . ' AS descripcion',
                $this->column('l', $columns, 'cantidad_dc', 'cantidad', '1'),
                $this->column('l', $columns, 'pvp_dc', 'precio_unitario', '0'),
                $this->column('l', $columns, 'descuento_dc', 'descuento', '0'),
                $legacySubtotal . ' AS subtotal',
                '0 AS total_iva',
                $legacySubtotal . ' AS total',
            ];
            $where = 'l.`cesta_dc_id` = :id';
        }

        $joinProduct = $origen === 'cesta' && $this->hasTable('productos') && isset($columns['producto_dc_id']) && isset($productColumns['id'])
            ? ' LEFT JOIN `productos` p ON p.`id` = l.`producto_dc_id`'
            : '';
        $sql = 'SELECT ' . implode(', ', $select) . ' FROM `' . $table . '` l' . $joinProduct . ' WHERE ' . $where . ' ORDER BY l.`id` ASC';

        return array_map(static fn (array $row): HistoricoLinea => new HistoricoLinea(
            (string) ($row['descripcion'] ?? ''),
            (string) ($row['cantidad'] ?? '0'),
            (string) ($row['precio_unitario'] ?? '0'),
            (string) ($row['descuento'] ?? '0'),
            (string) ($row['subtotal'] ?? '0'),
            (string) ($row['total_iva'] ?? '0'),
            (string) ($row['total'] ?? '0'),
        ), $this->connection->fetchAllAssociative($sql, ['id' => $id]));
    }

    private function fromRow(array $row): HistoricoDocumento
    {
        $date = null;
        if (!empty($row['fecha_emision'])) {
            try { $date = new \DateTimeImmutable((string) $row['fecha_emision']); } catch (\Exception) { }
        }
        $cliente = trim(implode(' ', array_filter([(string) ($row['cliente_nombre'] ?? ''), (string) ($row['cliente_apellidos'] ?? '')])));
        $numero = $row['numero'] !== null ? (int) $row['numero'] : null;

        return new HistoricoDocumento(
            (string) $row['origen'],
            (int) $row['id'],
            (string) $row['tipo_documento'],
            $row['serie'] !== null ? (string) $row['serie'] : null,
            $numero,
            $date,
            $cliente !== '' ? $cliente : null,
            $row['cliente_dni'] !== null ? (string) $row['cliente_dni'] : null,
            $row['cliente_direccion'] !== null ? (string) $row['cliente_direccion'] : null,
            (string) ($row['base_imponible'] ?? '0'),
            (string) ($row['total_iva'] ?? '0'),
            (string) ($row['total'] ?? '0'),
            $row['estado_cobro'] !== null ? (string) $row['estado_cobro'] : null,
            $row['estado_comercial'] !== null ? (string) $row['estado_comercial'] : null,
            $row['pdf_original'] !== null ? (string) $row['pdf_original'] : null,
            [],
            $row['documento_rectificado_id'] !== null ? (string) $row['documento_rectificado_id'] : null,
        );
    }

    private function hasTable(string $table): bool
    {
        return in_array($table, $this->tableNames(), true);
    }

    private function tableNames(): array
    {
        return $this->tables ??= array_map(
            static fn (array $row): string => (string) $row['table_name'],
            $this->connection->fetchAllAssociative(
                'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
            )
        );
    }

    private function columns(string $table): array
    {
        if (isset($this->columns[$table])) {
            return $this->columns[$table];
        }
        if (!$this->hasTable($table)) {
            return $this->columns[$table] = [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :table',
            ['table' => $table]
        );

        return $this->columns[$table] = array_fill_keys(array_map(static fn (array $row): string => (string) $row['column_name'], $rows), true);
    }

    private function column(string $alias, array $columns, string $name, string $as, string $fallback = 'NULL', bool $withAlias = true): string
    {
        $expression = isset($columns[$name]) ? $alias . '.`' . $name . '`' : $fallback;
        return $withAlias ? $expression . ' AS `' . $as . '`' : $expression;
    }

    /** @return array{0: string[], 1: array<string, mixed>} */
    private function where(array $filters, string $alias, array $columns, string $source): array
    {
        $where = [];
        $params = [];
        $dateColumn = $source === 'cesta' ? 'fecha_cs' : 'fecha_emision';
        if (isset($columns[$dateColumn])) {
            $where[] = $alias . '.`' . $dateColumn . '` < :historico_hasta';
            $params['historico_hasta'] = '2027-01-01';
            if (!empty($filters['fechaDesde'])) {
                $where[] = $alias . '.`' . $dateColumn . '` >= :fecha_desde';
                $params['fecha_desde'] = $filters['fechaDesde'];
            }
            if (!empty($filters['fechaHasta'])) {
                $where[] = $alias . '.`' . $dateColumn . '` < :fecha_hasta';
                $params['fecha_hasta'] = (new \DateTimeImmutable($filters['fechaHasta']))->modify('+1 day')->format('Y-m-d');
            }
        }
        if ($source === 'documento' && isset($columns['tipo_documento'])) {
            $where[] = $alias . '.`tipo_documento` IN (\'factura\', \'ticket\', \'ticket_rectificativo\')';
        }
        if (!empty($filters['id']) && isset($columns['id'])) {
            $where[] = $alias . '.`id` = :historico_id';
            $params['historico_id'] = (int) $filters['id'];
        }
        $clientJoinAvailable = $source === 'documento'
            ? $this->hasTable('clientes') && isset($columns['cliente_id'])
            : $this->hasTable('clientes')
                && $this->hasTable('presupuestos')
                && isset($columns['prespuesto_cs_id'], $this->columns('presupuestos')['cliente_pe_id']);
        if (!empty($filters['cliente']) && $clientJoinAvailable) {
            $like = '%' . $filters['cliente'] . '%';
            if ($source === 'documento') {
                $where[] = "CONCAT_WS(' ', c.`nombre_cl`, c.`apellidos_cl`, c.`dni`, c.`direccion_cl`) LIKE :cliente";
            } else {
                $where[] = "CONCAT_WS(' ', cl.`nombre_cl`, cl.`apellidos_cl`, cl.`dni`, cl.`direccion_cl`) LIKE :cliente";
            }
            $params['cliente'] = $like;
        }
        if (!empty($filters['numero'])) {
            $like = '%' . $filters['numero'] . '%';
            $numberParts = $source === 'documento'
                ? array_values(array_filter(['serie', 'numero', 'tpv_numero_ticket_local'], static fn (string $column): bool => isset($columns[$column])))
                : array_values(array_filter(['numticket_cs', 'tpv_numero_ticket_local'], static fn (string $column): bool => isset($columns[$column])));
            if ($numberParts) {
                $numberExpressions = array_map(
                    static fn (string $column): string => $column === 'numero' ? "LPAD({$alias}.`numero`, 4, '0')" : "{$alias}.`{$column}`",
                    $numberParts
                );
                $where[] = 'CONCAT_WS(\'-\', ' . implode(', ', $numberExpressions) . ') LIKE :numero';
            }
            $params['numero'] = $like;
        }

        return [$where ?: ['1 = 1'], $params];
    }
}

<?php
/**
 * Copia de las filas de un pedido antes de cada cambio, registro de quién
 * cambió qué y posibilidad de deshacer.
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class JosraeditapedidosHistorial
{
    /** Columnas del pedido que cambian solas (estados) y no cuentan como edición ni se deshacen */
    protected static $volatiles = array('current_state', 'valid', 'date_upd');

    /* ------------------------------ SQL con motivo ------------------------------ */

    /** Ejecuta y, si falla, lanza una excepción con el motivo de la base de datos */
    public static function sql($sql)
    {
        if (!Db::getInstance()->execute($sql)) {
            throw new Exception('Error de base de datos: ' . Db::getInstance()->getMsgError());
        }

        return true;
    }

    public static function valor($v)
    {
        if ($v === null) {
            return 'NULL';
        }
        if (is_float($v)) {
            $v = number_format($v, 6, '.', '');
        }

        return "'" . pSQL((string) $v, true) . "'";
    }

    public static function insertar($tabla, array $fila)
    {
        $cols = array();
        $vals = array();
        foreach ($fila as $c => $v) {
            $cols[] = '`' . bqSQL($c) . '`';
            $vals[] = self::valor($v);
        }
        self::sql('INSERT INTO `' . _DB_PREFIX_ . $tabla . '` (' . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ')');

        return (int) Db::getInstance()->Insert_ID();
    }

    public static function actualizar($tabla, array $fila, $where)
    {
        if (!$fila) {
            return true;
        }
        $set = array();
        foreach ($fila as $c => $v) {
            $set[] = '`' . bqSQL($c) . '` = ' . self::valor($v);
        }

        return self::sql('UPDATE `' . _DB_PREFIX_ . $tabla . '` SET ' . implode(', ', $set) . ' WHERE ' . $where);
    }

    public static function filas($sql)
    {
        $r = Db::getInstance()->executeS($sql, true, false);
        if ($r === false) {
            throw new Exception('Error de base de datos: ' . Db::getInstance()->getMsgError());
        }

        return is_array($r) ? $r : array();
    }

    /** ¿Existe la columna en esta tienda? (depende de la versión y de otros módulos) */
    public static function hayColumna($tabla, $columna)
    {
        static $cache = array();
        if (!isset($cache[$tabla])) {
            $cache[$tabla] = array();
            foreach (self::filas('SHOW COLUMNS FROM `' . _DB_PREFIX_ . bqSQL($tabla) . '`') as $c) {
                $cache[$tabla][$c['Field']] = $c['Type'];
            }
        }

        return isset($cache[$tabla][$columna]) ? $cache[$tabla][$columna] : false;
    }

    /* ------------------------------ Copia del pedido ------------------------------ */

    protected static function ids(array $filas, $col)
    {
        $ids = array();
        foreach ($filas as $f) {
            $ids[] = (int) $f[$col];
        }

        return $ids ? implode(',', $ids) : '0';
    }

    /** Todas las filas de un pedido, tal cual están en la base de datos */
    public static function copia($idOrder)
    {
        $p = _DB_PREFIX_;
        $id = (int) $idOrder;
        $orders = self::filas('SELECT * FROM `' . $p . 'orders` WHERE id_order = ' . $id);
        if (!$orders) {
            throw new Exception('El pedido ' . $id . ' no existe.');
        }
        $o = $orders[0];
        $c = array('orders' => $orders);
        $c['cart'] = self::filas('SELECT id_cart, id_customer, id_address_delivery, id_address_invoice, secure_key FROM `' . $p . 'cart` WHERE id_cart = ' . (int) $o['id_cart']);
        $c['cart_product'] = self::filas('SELECT * FROM `' . $p . 'cart_product` WHERE id_cart = ' . (int) $o['id_cart'] . ' ORDER BY id_product, id_product_attribute, id_customization, id_address_delivery');
        $c['order_detail'] = self::filas('SELECT * FROM `' . $p . 'order_detail` WHERE id_order = ' . $id . ' ORDER BY id_order_detail');
        $c['order_detail_tax'] = self::filas('SELECT * FROM `' . $p . 'order_detail_tax` WHERE id_order_detail IN (' . self::ids($c['order_detail'], 'id_order_detail') . ') ORDER BY id_order_detail, id_tax');
        $c['order_invoice'] = self::filas('SELECT * FROM `' . $p . 'order_invoice` WHERE id_order = ' . $id . ' ORDER BY id_order_invoice');
        $c['order_invoice_tax'] = self::filas('SELECT * FROM `' . $p . 'order_invoice_tax` WHERE id_order_invoice IN (' . self::ids($c['order_invoice'], 'id_order_invoice') . ') ORDER BY id_order_invoice, `type`, id_tax');
        $c['order_invoice_payment'] = self::filas('SELECT * FROM `' . $p . 'order_invoice_payment` WHERE id_order = ' . $id . ' ORDER BY id_order_invoice, id_order_payment');
        $c['order_payment'] = self::filas('SELECT * FROM `' . $p . 'order_payment` WHERE order_reference = ' . self::valor((string) $o['reference']) . ' ORDER BY id_order_payment');
        $c['order_carrier'] = self::filas('SELECT * FROM `' . $p . 'order_carrier` WHERE id_order = ' . $id . ' ORDER BY id_order_carrier');
        $c['order_cart_rule'] = self::filas('SELECT * FROM `' . $p . 'order_cart_rule` WHERE id_order = ' . $id . ' ORDER BY id_order_cart_rule');
        $c['order_slip'] = self::filas('SELECT * FROM `' . $p . 'order_slip` WHERE id_order = ' . $id . ' ORDER BY id_order_slip');
        $c['order_slip_detail'] = self::filas('SELECT * FROM `' . $p . 'order_slip_detail` WHERE id_order_slip IN (' . self::ids($c['order_slip'], 'id_order_slip') . ') ORDER BY id_order_slip, id_order_detail');
        $c['josraeditapedidos_nota'] = self::filas('SELECT * FROM `' . $p . 'josraeditapedidos_nota` WHERE id_order = ' . $id);

        return $c;
    }

    public static function huella(array $copia)
    {
        foreach ($copia['orders'] as &$o) {
            foreach (self::$volatiles as $col) {
                unset($o[$col]);
            }
        }
        unset($o);

        return sha1(json_encode($copia));
    }

    /**
     * Hace un cambio dentro de una transacción y lo apunta en el historial.
     * $cambio recibe la copia anterior y devuelve array('resumen' => string[], 'stock' => array).
     * El stock se mueve después de confirmar, porque PrestaShop apunta sus movimientos por otra conexión.
     */
    public static function ejecutar($idOrder, $tipo, $cambio, $deshacible = true)
    {
        $antes = self::copia($idOrder);
        self::sql('START TRANSACTION');
        try {
            $r = call_user_func($cambio, $antes);
            self::sql('COMMIT');
        } catch (Exception $e) {
            Db::getInstance()->execute('ROLLBACK');
            throw $e;
        } catch (Throwable $e) {
            Db::getInstance()->execute('ROLLBACK');
            throw new Exception($e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        }

        self::limpiarCache($idOrder);
        $stock = isset($r['stock']) ? $r['stock'] : array();
        $avisos = self::moverStock($stock);
        $despues = self::copia($idOrder);
        self::insertar('josraeditapedidos_log', array(
            'id_order' => (int) $idOrder,
            'id_employee' => self::empleado(),
            'tipo' => $tipo,
            'resumen' => implode("\n", $r['resumen']),
            'antes' => $deshacible ? json_encode($antes) : null,
            'huella' => self::huella($despues),
            'stock' => json_encode($stock),
            'total_antes' => (float) $antes['orders'][0]['total_paid'],
            'total_despues' => (float) $despues['orders'][0]['total_paid'],
            'date_add' => date('Y-m-d H:i:s'),
        ));
        $avisos = array_merge($avisos, self::avisarModulos($idOrder));

        return $avisos;
    }

    /** Apunta algo que no se puede deshacer desde aquí (estados, correos…) */
    public static function apuntar($idOrder, $tipo, $texto)
    {
        $total = (float) Db::getInstance()->getValue('SELECT total_paid FROM `' . _DB_PREFIX_ . 'orders` WHERE id_order = ' . (int) $idOrder, false);
        self::insertar('josraeditapedidos_log', array(
            'id_order' => (int) $idOrder, 'id_employee' => self::empleado(), 'tipo' => $tipo, 'resumen' => $texto,
            'total_antes' => $total, 'total_despues' => $total, 'date_add' => date('Y-m-d H:i:s'),
        ));
    }

    public static function empleado()
    {
        $e = Context::getContext()->employee;

        return $e ? (int) $e->id : 0;
    }

    public static function limpiarCache($idOrder)
    {
        Cache::clean('objectmodel_Order_' . (int) $idOrder . '_*');
        Cache::clean('objectmodel_OrderInvoice_*');
        Cache::clean('objectmodel_OrderDetail_*');
        Cache::clean('order_invoice_paid_*');
    }

    /** Los demás módulos se enteran como si se hubiera editado en la ficha nativa */
    protected static function avisarModulos($idOrder)
    {
        try {
            $order = new Order((int) $idOrder);
            Hook::exec('actionObjectOrderUpdateAfter', array('object' => $order));
            Hook::exec('actionOrderEdited', array('order' => $order));
        } catch (Exception $e) {
            return array('El cambio está guardado, pero otro módulo ha dado un error al enterarse: ' . $e->getMessage());
        } catch (Throwable $e) {
            return array('El cambio está guardado, pero otro módulo ha dado un error al enterarse: ' . $e->getMessage());
        }

        return array();
    }

    /** $mov: lista de array(id_product, id_product_attribute, cantidad a sumar, id_shop, nombre) */
    public static function moverStock(array $mov)
    {
        $avisos = array();
        foreach ($mov as $m) {
            if (!(int) $m[2]) {
                continue;
            }
            try {
                $ok = StockAvailable::updateQuantity((int) $m[0], (int) $m[1], (int) $m[2], (int) $m[3]);
            } catch (Exception $e) {
                $ok = false;
            } catch (Throwable $e) {
                $ok = false;
            }
            if (!$ok) {
                $avisos[] = 'No se ha podido ajustar el stock de «' . $m[4] . '» (' . ($m[2] > 0 ? '+' : '') . (int) $m[2] . '): revísalo a mano. Puede que el producto ya no exista.';
            }
        }

        return $avisos;
    }

    /* ------------------------------ Lista y deshacer ------------------------------ */

    public static function lista($idOrder)
    {
        $r = self::filas('SELECT l.id_log, l.tipo, l.resumen, l.total_antes, l.total_despues, l.deshecho, l.date_add,
                (l.antes IS NOT NULL) AS deshacible, CONCAT(e.firstname, \' \', e.lastname) AS empleado
            FROM `' . _DB_PREFIX_ . 'josraeditapedidos_log` l
            LEFT JOIN `' . _DB_PREFIX_ . 'employee` e ON e.id_employee = l.id_employee
            WHERE l.id_order = ' . (int) $idOrder . ' ORDER BY l.id_log DESC LIMIT 100');
        // Solo se puede deshacer el último cambio pendiente
        $visto = false;
        foreach ($r as &$f) {
            $puede = !$visto && (int) $f['deshacible'] && !(int) $f['deshecho'];
            if ($puede) {
                $visto = true;
            }
            $f['puede'] = $puede ? 1 : 0;
        }

        return $r;
    }

    public static function deshacer($idOrder, $idLog)
    {
        $log = self::filas('SELECT * FROM `' . _DB_PREFIX_ . 'josraeditapedidos_log` WHERE id_order = ' . (int) $idOrder . ' AND deshecho = 0 AND antes IS NOT NULL ORDER BY id_log DESC LIMIT 1');
        if (!$log || (int) $log[0]['id_log'] !== (int) $idLog) {
            throw new Exception('Solo se puede deshacer el último cambio de este pedido. Recarga la página para ver cuál es.');
        }
        $log = $log[0];
        $antes = json_decode($log['antes'], true);
        if (!is_array($antes) || empty($antes['orders'])) {
            throw new Exception('La copia de ese cambio está dañada y no se puede restaurar.');
        }
        if (self::huella(self::copia($idOrder)) !== $log['huella']) {
            throw new Exception('No se puede deshacer: el pedido ha cambiado después por otra vía (la ficha de PrestaShop, una factura o albarán nuevos, un pago u otro módulo) y se perdería ese cambio.');
        }
        foreach ($antes['order_invoice'] as $f) {
            if ((int) $f['number'] && JosraeditapedidosFacturas::ocupado((int) $f['number'], (int) Tools::substr($f['date_add'], 0, 4), $idOrder)) {
                throw new Exception('No se puede deshacer: el número de factura ' . (int) $f['number'] . ' ya lo usa otro pedido.');
            }
        }
        $stock = json_decode((string) $log['stock'], true);
        $inverso = array();
        foreach (is_array($stock) ? $stock : array() as $m) {
            $m[2] = -1 * (int) $m[2];
            $inverso[] = $m;
        }

        return self::ejecutar($idOrder, 'deshacer', function ($ahora) use ($antes, $idOrder, $log, $inverso) {
            JosraeditapedidosHistorial::restaurar($idOrder, $ahora, $antes);
            JosraeditapedidosHistorial::actualizar('josraeditapedidos_log', array('deshecho' => 1), 'id_log = ' . (int) $log['id_log']);
            foreach ($antes['order_invoice'] as $f) {
                if ((int) $f['number']) {
                    JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'josraeditapedidos_libre` WHERE id_order = ' . (int) $idOrder . ' AND numero = ' . (int) $f['number']);
                }
            }

            return array(
                'resumen' => array('Deshecho el cambio del ' . date('d/m/Y H:i', strtotime($log['date_add'])) . ':', $log['resumen']),
                'stock' => $inverso,
            );
        }, false);
    }

    public static function restaurar($idOrder, array $ahora, array $antes)
    {
        $p = _DB_PREFIX_;
        $id = (int) $idOrder;

        $o = $antes['orders'][0];
        foreach (self::$volatiles as $col) {
            unset($o[$col]);
        }
        unset($o['id_order']);
        $o['date_upd'] = date('Y-m-d H:i:s');
        self::actualizar('orders', $o, 'id_order = ' . $id);

        if (!empty($antes['cart'][0])) {
            $cart = $antes['cart'][0];
            unset($cart['id_cart']);
            self::actualizar('cart', $cart, 'id_cart = ' . (int) $antes['cart'][0]['id_cart']);
        }

        $detalles = self::ids(array_merge($ahora['order_detail'], $antes['order_detail']), 'id_order_detail');
        $facturas = self::ids(array_merge($ahora['order_invoice'], $antes['order_invoice']), 'id_order_invoice');
        $pagos = self::ids(array_merge($ahora['order_payment'], $antes['order_payment']), 'id_order_payment');
        $abonos = self::ids(array_merge($ahora['order_slip'], $antes['order_slip']), 'id_order_slip');
        $borrar = array(
            'cart_product' => 'id_cart = ' . (int) $antes['orders'][0]['id_cart'],
            'order_detail_tax' => 'id_order_detail IN (' . $detalles . ')',
            'order_detail' => 'id_order = ' . $id,
            'order_invoice_tax' => 'id_order_invoice IN (' . $facturas . ')',
            'order_invoice_payment' => 'id_order = ' . $id,
            'order_invoice' => 'id_order = ' . $id,
            'order_payment' => 'id_order_payment IN (' . $pagos . ')',
            'order_carrier' => 'id_order = ' . $id,
            'order_cart_rule' => 'id_order = ' . $id,
            'order_slip_detail' => 'id_order_slip IN (' . $abonos . ')',
            'order_slip' => 'id_order = ' . $id,
            'josraeditapedidos_nota' => 'id_order = ' . $id,
        );
        foreach ($borrar as $tabla => $where) {
            self::sql('DELETE FROM `' . $p . $tabla . '` WHERE ' . $where);
            foreach ($antes[$tabla] as $fila) {
                self::insertar($tabla, $fila);
            }
        }
    }
}

<?php
/**
 * Borrar facturas, albaranes y abonos, y volver a usar los números de factura
 * que quedan libres.
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class JosraeditapedidosFacturas
{
    /** ¿La numeración empieza de nuevo cada año? */
    protected static function porAnio()
    {
        return (bool) Configuration::get('PS_INVOICE_RESET');
    }

    /** ¿Hay otra factura con ese número (y año, si la numeración es anual)? */
    public static function ocupado($numero, $anio, $salvoPedido = 0)
    {
        return (bool) Db::getInstance()->getValue('SELECT id_order_invoice FROM `' . _DB_PREFIX_ . 'order_invoice`
            WHERE `number` = ' . (int) $numero
            . (self::porAnio() ? ' AND YEAR(date_add) = ' . (int) $anio : '')
            . ($salvoPedido ? ' AND id_order <> ' . (int) $salvoPedido : ''), false);
    }

    /** Números que dejaron las facturas borradas y que nadie ha vuelto a usar */
    public static function getLibres()
    {
        $r = JosraeditapedidosHistorial::filas('SELECT l.numero, l.anio, MAX(l.fecha_factura) AS fecha_factura, MAX(l.id_order) AS id_order
            FROM `' . _DB_PREFIX_ . 'josraeditapedidos_libre` l
            GROUP BY l.numero, l.anio ORDER BY l.anio, l.numero');
        $libres = array();
        foreach ($r as $f) {
            if (!self::ocupado((int) $f['numero'], (int) $f['anio'])) {
                // Sin numeración anual, el mismo número solo sale una vez
                $clave = self::porAnio() ? $f['anio'] . '-' . $f['numero'] : $f['numero'];
                $f['fecha'] = date('d/m/Y', strtotime($f['fecha_factura']));
                $libres[$clave] = $f;
            }
        }

        return array_values($libres);
    }

    public static function siguiente($idShop)
    {
        $n = (int) Configuration::get('PS_INVOICE_START_NUMBER', null, null, (int) $idShop);

        return $n ? $n : (int) Order::getLastInvoiceNumber() + 1;
    }

    protected static function setInicio($numero, $idShop)
    {
        Configuration::updateValue('PS_INVOICE_START_NUMBER', $numero ? (int) $numero : false, false, null, (int) $idShop);
    }

    /**
     * Reparto automático: deja preparado el número libre más bajo para la próxima factura.
     * Usa el ajuste nativo «Número de factura» de PrestaShop, que se gasta una sola vez.
     */
    public static function prepararNumeroLibre($idShop)
    {
        if (!(int) Configuration::getGlobalValue('JOSRAEDITAPEDIDOS_AUTO')
            || (int) Configuration::get('PS_INVOICE_START_NUMBER', null, null, (int) $idShop)) {
            return;
        }
        foreach (self::getLibres() as $l) {
            if (!self::porAnio() || (int) $l['anio'] === (int) date('Y')) {
                self::setInicio((int) $l['numero'], $idShop);

                return;
            }
        }
    }

    /** Quita el número preparado si era uno de los libres (al apagar el reparto automático) */
    public static function soltarNumeroPreparado()
    {
        $numeros = array();
        foreach (self::getLibres() as $l) {
            $numeros[] = (int) $l['numero'];
        }
        foreach (Shop::getShops(false, null, true) as $idShop) {
            $n = (int) Configuration::get('PS_INVOICE_START_NUMBER', null, null, (int) $idShop);
            if ($n && in_array($n, $numeros, true)) {
                self::setInicio(0, $idShop);
            }
        }
    }

    protected static function factura(array $copia, $idInvoice)
    {
        foreach ($copia['order_invoice'] as $f) {
            if ((int) $f['id_order_invoice'] === (int) $idInvoice) {
                return $f;
            }
        }
        throw new Exception('Ese documento ya no existe en el pedido. Recarga la página.');
    }

    /** Número y fecha de factura que deben quedar en el pedido según sus facturas */
    protected static function sincronizarPedido($idOrder)
    {
        $f = JosraeditapedidosHistorial::filas('SELECT `number`, date_add FROM `' . _DB_PREFIX_ . 'order_invoice` WHERE id_order = ' . (int) $idOrder . ' AND `number` > 0 ORDER BY id_order_invoice DESC LIMIT 1');
        $a = JosraeditapedidosHistorial::filas('SELECT delivery_number, delivery_date FROM `' . _DB_PREFIX_ . 'order_invoice` WHERE id_order = ' . (int) $idOrder . ' AND delivery_number > 0 ORDER BY id_order_invoice DESC LIMIT 1');
        JosraeditapedidosHistorial::actualizar('orders', array(
            'invoice_number' => $f ? (int) $f[0]['number'] : 0,
            'invoice_date' => $f ? $f[0]['date_add'] : '0000-00-00 00:00:00',
            'delivery_number' => $a ? (int) $a[0]['delivery_number'] : 0,
            'delivery_date' => $a ? $a[0]['delivery_date'] : '0000-00-00 00:00:00',
            'date_upd' => date('Y-m-d H:i:s'),
        ), 'id_order = ' . (int) $idOrder);
    }

    protected static function quitarFila($idOrder, $idInvoice)
    {
        JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'order_invoice` WHERE id_order_invoice = ' . (int) $idInvoice);
        foreach (array('order_detail', 'order_carrier', 'order_cart_rule') as $tabla) {
            JosraeditapedidosHistorial::actualizar($tabla, array('id_order_invoice' => 0), 'id_order = ' . (int) $idOrder . ' AND id_order_invoice = ' . (int) $idInvoice);
        }
    }

    public static function borrarFactura(Order $order, $idInvoice)
    {
        $idOrder = (int) $order->id;
        $idShop = (int) $order->id_shop;
        $avisos = JosraeditapedidosHistorial::ejecutar($idOrder, 'factura', function ($copia) use ($idOrder, $idInvoice, $idShop) {
            return JosraeditapedidosFacturas::aplicarBorrarFactura($copia, $idOrder, $idInvoice, $idShop);
        });
        self::prepararNumeroLibre($idShop);

        return $avisos;
    }

    public static function aplicarBorrarFactura(array $copia, $idOrder, $idInvoice, $idShop)
    {
        $f = self::factura($copia, $idInvoice);
        $numero = (int) $f['number'];
        if (!$numero) {
            throw new Exception('Ese documento no tiene número de factura.');
        }
        JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'order_invoice_tax` WHERE id_order_invoice = ' . (int) $idInvoice);
        JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'order_invoice_payment` WHERE id_order_invoice = ' . (int) $idInvoice);
        if ((int) $f['delivery_number']) {
            // La misma fila lleva el albarán: se queda, sin número de factura
            JosraeditapedidosHistorial::actualizar('order_invoice', array('number' => 0), 'id_order_invoice = ' . (int) $idInvoice);
        } else {
            self::quitarFila($idOrder, $idInvoice);
        }
        self::sincronizarPedido($idOrder);
        JosraeditapedidosHistorial::insertar('josraeditapedidos_libre', array(
            'id_shop' => (int) $idShop,
            'numero' => $numero,
            'anio' => (int) Tools::substr($f['date_add'], 0, 4),
            'fecha_factura' => $f['date_add'],
            'id_order' => (int) $idOrder,
            'id_employee' => JosraeditapedidosHistorial::empleado(),
            'date_add' => date('Y-m-d H:i:s'),
        ));

        return array('resumen' => array('Borrada la factura ' . $numero . ' del ' . date('d/m/Y', strtotime($f['date_add'])) . '. El número queda libre.'));
    }

    public static function borrarAlbaran(Order $order, $idInvoice)
    {
        $idOrder = (int) $order->id;

        return JosraeditapedidosHistorial::ejecutar($idOrder, 'albaran', function ($copia) use ($idOrder, $idInvoice) {
            return JosraeditapedidosFacturas::aplicarBorrarAlbaran($copia, $idOrder, $idInvoice);
        });
    }

    public static function aplicarBorrarAlbaran(array $copia, $idOrder, $idInvoice)
    {
        $f = self::factura($copia, $idInvoice);
        if (!(int) $f['delivery_number']) {
            throw new Exception('Ese documento no tiene número de albarán.');
        }
        if ((int) $f['number']) {
            JosraeditapedidosHistorial::actualizar('order_invoice', array('delivery_number' => 0, 'delivery_date' => '0000-00-00 00:00:00'), 'id_order_invoice = ' . (int) $idInvoice);
        } else {
            JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'order_invoice_tax` WHERE id_order_invoice = ' . (int) $idInvoice);
            self::quitarFila($idOrder, $idInvoice);
        }
        self::sincronizarPedido($idOrder);

        return array('resumen' => array('Borrado el albarán ' . (int) $f['delivery_number'] . '.'));
    }

    public static function borrarAbono(Order $order, $idSlip)
    {
        $idOrder = (int) $order->id;

        return JosraeditapedidosHistorial::ejecutar($idOrder, 'abono', function ($copia) use ($idOrder, $idSlip) {
            return JosraeditapedidosFacturas::aplicarBorrarAbono($copia, $idOrder, $idSlip);
        });
    }

    public static function aplicarBorrarAbono(array $copia, $idOrder, $idSlip)
    {
        $existe = false;
        foreach ($copia['order_slip'] as $s) {
            $existe = $existe || (int) $s['id_order_slip'] === (int) $idSlip;
        }
        if (!$existe) {
            throw new Exception('Ese abono ya no existe en el pedido. Recarga la página.');
        }
        foreach ($copia['order_slip_detail'] as $d) {
            if ((int) $d['id_order_slip'] !== (int) $idSlip) {
                continue;
            }
            // Las unidades dejan de contar como reembolsadas
            $set = '`product_quantity_refunded` = IF(`product_quantity_refunded` > ' . (int) $d['product_quantity'] . ', `product_quantity_refunded` - ' . (int) $d['product_quantity'] . ', 0)';
            foreach (array('excl', 'incl') as $t) {
                if (JosraeditapedidosHistorial::hayColumna('order_detail', 'total_refunded_tax_' . $t)) {
                    $set .= ', `total_refunded_tax_' . $t . '` = GREATEST(0, `total_refunded_tax_' . $t . '` - ' . (float) $d['total_price_tax_' . $t] . ')';
                }
            }
            JosraeditapedidosHistorial::sql('UPDATE `' . _DB_PREFIX_ . 'order_detail` SET ' . $set . ' WHERE id_order_detail = ' . (int) $d['id_order_detail']);
        }
        JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'order_slip_detail` WHERE id_order_slip = ' . (int) $idSlip);
        JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'order_slip` WHERE id_order_slip = ' . (int) $idSlip);

        return array('resumen' => array('Borrado el abono ' . (int) $idSlip . '. El stock no se ha movido.'));
    }

    /** $numero 0 = el siguiente que toque. $fecha en formato Y-m-d H:i:s */
    public static function generar(Order $order, $numero, $fecha)
    {
        $idOrder = (int) $order->id;
        $idShop = (int) $order->id_shop;
        $anio = (int) Tools::substr($fecha, 0, 4);
        if (!Configuration::get('PS_INVOICE')) {
            throw new Exception('Las facturas están desactivadas en Pedidos > Facturas.');
        }
        if ($order->hasInvoice()) {
            throw new Exception('El pedido ya tiene factura. Bórrala antes de generar otra.');
        }
        if ($numero && self::ocupado($numero, $anio)) {
            throw new Exception('El número de factura ' . (int) $numero . ' ya está usado.');
        }
        if ($numero && self::porAnio()) {
            $vale = false;
            foreach (self::getLibres() as $l) {
                $vale = $vale || ((int) $l['numero'] === (int) $numero && (int) $l['anio'] === $anio);
            }
            if (!$vale) {
                throw new Exception('La numeración empieza cada año: la fecha tiene que ser del mismo año que el número libre.');
            }
        }
        if (!$numero && self::porAnio() && $anio !== (int) date('Y')) {
            throw new Exception('La numeración empieza cada año: con el número automático, la fecha tiene que ser de ' . date('Y') . '.');
        }

        $previo = (int) Configuration::get('PS_INVOICE_START_NUMBER', null, null, $idShop);
        if ($numero) {
            self::setInicio($numero, $idShop);
        }
        try {
            $avisos = JosraeditapedidosHistorial::ejecutar($idOrder, 'factura', function () use ($order, $idOrder, $numero, $fecha) {
                $order->setInvoice(true);
                $f = JosraeditapedidosHistorial::filas('SELECT id_order_invoice, `number` FROM `' . _DB_PREFIX_ . 'order_invoice` WHERE id_order = ' . $idOrder . ' AND `number` > 0 ORDER BY id_order_invoice DESC LIMIT 1');
                if (!$f) {
                    throw new Exception('PrestaShop no ha creado la factura.');
                }
                if ($numero && (int) $f[0]['number'] !== (int) $numero) {
                    throw new Exception('PrestaShop ha asignado el número ' . (int) $f[0]['number'] . ' en vez del ' . (int) $numero . '. No se ha guardado nada.');
                }
                JosraeditapedidosHistorial::actualizar('order_invoice', array('date_add' => $fecha), 'id_order_invoice = ' . (int) $f[0]['id_order_invoice']);
                JosraeditapedidosHistorial::actualizar('orders', array('invoice_date' => $fecha), 'id_order = ' . $idOrder);

                return array('resumen' => array('Generada la factura ' . (int) $f[0]['number'] . ' con fecha ' . date('d/m/Y', strtotime($fecha)) . '.'));
            }, false);
        } catch (Exception $e) {
            // El ROLLBACK ha devuelto el ajuste a la base de datos: se relee antes de restaurarlo
            Configuration::loadConfiguration();
            self::setInicio($previo, $idShop);
            throw $e;
        }
        if ($numero && $previo && $previo !== (int) $numero) {
            self::setInicio($previo, $idShop);
        }

        return $avisos;
    }
}

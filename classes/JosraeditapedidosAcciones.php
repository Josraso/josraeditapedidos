<?php
/**
 * Acciones que se aplican al momento: estados, duplicar pedido y correo al cliente.
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class JosraeditapedidosAcciones
{
    public static function cambiarEstado(Order $order, $idEstado, $avisar)
    {
        $idLang = (int) Context::getContext()->language->id;
        $estado = new OrderState((int) $idEstado, $idLang);
        if (!Validate::isLoadedObject($estado)) {
            throw new Exception('Ese estado ya no existe.');
        }
        if ((int) $order->current_state === (int) $idEstado) {
            throw new Exception('El pedido ya está en ese estado.');
        }
        $h = new OrderHistory();
        $h->id_order = (int) $order->id;
        $h->id_employee = JosraeditapedidosHistorial::empleado();
        $h->changeIdOrderState((int) $idEstado, $order, !$order->hasInvoice());
        if ($avisar) {
            $vars = array();
            $carrier = new Carrier((int) $order->id_carrier, (int) $order->id_lang);
            $oc = new OrderCarrier((int) $order->getIdOrderCarrier());
            if ($oc->tracking_number && $carrier->url) {
                $vars['{followup}'] = str_replace('@', $oc->tracking_number, $carrier->url);
            }
            $ok = $h->addWithemail(true, $vars);
        } else {
            $ok = $h->add();
        }
        if (!$ok) {
            throw new Exception('El estado ha cambiado, pero no se ha podido completar el historial o el correo al cliente. Revísalo en la ficha del pedido.');
        }
        JosraeditapedidosHistorial::apuntar($order->id, 'estado', 'Estado cambiado a «' . $estado->name . '»' . ($avisar ? ', con aviso al cliente' : ''));
    }

    /** Quita una línea del historial de estados. Si era la actual, el pedido vuelve a la anterior. */
    public static function borrarEstado(Order $order, $idHistory)
    {
        $w = ' FROM `' . _DB_PREFIX_ . 'order_history` WHERE id_order = ' . (int) $order->id;
        $filas = JosraeditapedidosHistorial::filas('SELECT id_order_history, id_order_state' . $w . ' ORDER BY date_add DESC, id_order_history DESC');
        $resto = array();
        $esta = false;
        foreach ($filas as $f) {
            if ((int) $f['id_order_history'] === (int) $idHistory) {
                $esta = true;
            } else {
                $resto[] = $f;
            }
        }
        if (!$esta) {
            throw new Exception('Ese estado ya no está en el historial. Recarga la página.');
        }
        if (!$resto) {
            throw new Exception('No se puede borrar el único estado del pedido.');
        }
        JosraeditapedidosHistorial::sql('DELETE' . $w . ' AND id_order_history = ' . (int) $idHistory);
        $texto = 'Borrado un estado del historial';
        $nuevo = (int) $resto[0]['id_order_state'];
        if ((int) $filas[0]['id_order_history'] === (int) $idHistory && $nuevo !== (int) $order->current_state) {
            $os = new OrderState($nuevo, (int) Context::getContext()->language->id);
            JosraeditapedidosHistorial::actualizar('orders', array('current_state' => $nuevo, 'valid' => (int) $os->logable, 'date_upd' => date('Y-m-d H:i:s')), 'id_order = ' . (int) $order->id);
            $texto .= '. El pedido vuelve a «' . $os->name . '»';
        }
        JosraeditapedidosHistorial::limpiarCache($order->id);
        JosraeditapedidosHistorial::apuntar($order->id, 'estado', $texto . '.');
    }

    protected static function soloDefinidos(array $fila, array $definicion)
    {
        $r = array();
        foreach ($definicion['fields'] as $campo => $x) {
            if (array_key_exists($campo, $fila)) {
                $r[$campo] = $fila[$campo];
            }
        }

        return $r;
    }

    /** Pedido nuevo igual que este, sin factura, albarán, pagos ni correos */
    public static function duplicar(JosraeditapedidosMotor $m, $idEstado, $moverStock)
    {
        $estado = new OrderState((int) $idEstado, (int) Context::getContext()->language->id);
        if (!Validate::isLoadedObject($estado)) {
            throw new Exception('Elige el estado del pedido nuevo.');
        }
        $c = $m->copia;
        $o = $c['orders'][0];
        $hoy = date('Y-m-d H:i:s');
        $cero = '0000-00-00 00:00:00';
        $mov = array();
        JosraeditapedidosHistorial::sql('START TRANSACTION');
        try {
            // Carrito
            $cart = JosraeditapedidosHistorial::filas('SELECT * FROM `' . _DB_PREFIX_ . 'cart` WHERE id_cart = ' . (int) $o['id_cart']);
            $idCart = 0;
            if ($cart) {
                $f = self::soloDefinidos($cart[0], Cart::$definition);
                $f['date_add'] = $hoy;
                $f['date_upd'] = $hoy;
                $idCart = JosraeditapedidosHistorial::insertar('cart', $f);
                foreach ($c['cart_product'] as $x) {
                    $x['id_cart'] = $idCart;
                    $x['date_add'] = $hoy;
                    JosraeditapedidosHistorial::insertar('cart_product', $x);
                }
            }
            // Pedido: solo las columnas de PrestaShop, para no copiar datos de otros módulos (como el albarán de FacturaScripts)
            $f = array_merge(self::soloDefinidos($o, Order::$definition), array(
                'id_cart' => $idCart, 'current_state' => 0, 'valid' => 0, 'total_paid_real' => 0.0,
                'invoice_number' => 0, 'delivery_number' => 0, 'invoice_date' => $cero, 'delivery_date' => $cero,
                'date_add' => $hoy, 'date_upd' => $hoy, 'reference' => Order::generateReference(),
            ));
            if (isset($f['shipping_number'])) {
                $f['shipping_number'] = '';
            }
            $id = JosraeditapedidosHistorial::insertar('orders', $f);
            if ((string) $o['reference'] === (string) (int) $o['id_order']) {
                // La tienda usa el ID como referencia
                JosraeditapedidosHistorial::actualizar('orders', array('reference' => (string) $id), 'id_order = ' . $id);
            }
            foreach ($c['order_detail'] as $d) {
                $viejo = (int) $d['id_order_detail'];
                $x = self::soloDefinidos($d, OrderDetail::$definition);
                foreach (array('product_quantity_refunded', 'product_quantity_return', 'product_quantity_reinjected', 'total_refunded_tax_excl', 'total_refunded_tax_incl') as $col) {
                    if (array_key_exists($col, $x)) {
                        $x[$col] = 0;
                    }
                }
                $x['id_order'] = $id;
                $x['id_order_invoice'] = 0;
                $idd = JosraeditapedidosHistorial::insertar('order_detail', $x);
                foreach ($c['order_detail_tax'] as $t) {
                    if ((int) $t['id_order_detail'] === $viejo) {
                        $t['id_order_detail'] = $idd;
                        JosraeditapedidosHistorial::insertar('order_detail_tax', $t);
                    }
                }
                $mov[] = array((int) $d['product_id'], (int) $d['product_attribute_id'], -(int) $d['product_quantity'], (int) $d['id_shop'], $d['product_name']);
            }
            foreach ($c['order_carrier'] as $x) {
                $x = self::soloDefinidos($x, OrderCarrier::$definition);
                $x = array_merge($x, array('id_order' => $id, 'id_order_invoice' => 0, 'tracking_number' => '', 'date_add' => $hoy));
                JosraeditapedidosHistorial::insertar('order_carrier', $x);
            }
            foreach ($c['order_cart_rule'] as $x) {
                if (empty($x['deleted'])) {
                    $x = self::soloDefinidos($x, OrderCartRule::$definition);
                    $x = array_merge($x, array('id_order' => $id, 'id_order_invoice' => 0));
                    JosraeditapedidosHistorial::insertar('order_cart_rule', $x);
                }
            }
            JosraeditapedidosHistorial::sql('COMMIT');
        } catch (Exception $e) {
            Db::getInstance()->execute('ROLLBACK');
            throw $e;
        }

        $fuera = in_array((int) $idEstado, array((int) Configuration::get('PS_OS_CANCELED'), (int) Configuration::get('PS_OS_ERROR')), true);
        $avisos = $moverStock && !$fuera && Configuration::get('PS_STOCK_MANAGEMENT') ? JosraeditapedidosHistorial::moverStock($mov) : array();
        $h = new OrderHistory();
        $h->id_order = $id;
        $h->id_employee = JosraeditapedidosHistorial::empleado();
        $h->changeIdOrderState((int) $idEstado, new Order($id), true);
        $h->add();
        JosraeditapedidosHistorial::apuntar($id, 'duplicar', 'Creado como copia del pedido ' . (int) $o['id_order'] . '.');
        JosraeditapedidosHistorial::apuntar((int) $o['id_order'], 'duplicar', 'Duplicado en el pedido ' . $id . '.');

        return array('id' => $id, 'avisos' => $avisos);
    }

    /** Correo con el pedido tal como está ahora y, si ha cambiado, el total anterior */
    public static function correo($idOrder, $mensaje)
    {
        JosraeditapedidosHistorial::limpiarCache($idOrder);
        $order = new Order((int) $idOrder);
        $cliente = new Customer((int) $order->id_customer);
        $moneda = new Currency((int) $order->id_currency);
        $iso = Tools::strtolower((string) Language::getIsoById((int) $order->id_lang));
        $es = $iso === 'es' || (!is_dir(_PS_MODULE_DIR_ . 'josraeditapedidos/mails/' . $iso) && self::isoTienda() === 'es');
        $t = $es
            ? array('asunto' => 'Tu pedido %s ha cambiado', 'prod' => 'Productos', 'env' => 'Envío', 'envol' => 'Envoltorio', 'dto' => 'Descuentos', 'total' => 'Total', 'antes' => 'Total anterior', 'pend' => 'Pendiente de pago', 'dev' => 'A tu favor')
            : array('asunto' => 'Your order %s has been updated', 'prod' => 'Products', 'env' => 'Shipping', 'envol' => 'Gift wrapping', 'dto' => 'Discounts', 'total' => 'Total', 'antes' => 'Previous total', 'pend' => 'Amount due', 'dev' => 'In your favour');

        $html = '';
        $txt = '';
        foreach ($order->getProductsDetail() as $d) {
            $imp = JosraeditapedidosMotor::formatear($d['total_price_tax_incl'], $moneda);
            $html .= self::fila((int) $d['product_quantity'] . ' × ' . $d['product_name'], $imp);
            $txt .= (int) $d['product_quantity'] . ' x ' . $d['product_name'] . ': ' . $imp . "\n";
        }
        $tot = array(array($t['prod'], (float) $order->total_products_wt), array($t['env'], (float) $order->total_shipping_tax_incl));
        if ((float) $order->total_wrapping_tax_incl) {
            $tot[] = array($t['envol'], (float) $order->total_wrapping_tax_incl);
        }
        if ((float) $order->total_discounts_tax_incl) {
            $tot[] = array($t['dto'], -(float) $order->total_discounts_tax_incl);
        }
        $log = JosraeditapedidosHistorial::filas('SELECT total_antes FROM `' . _DB_PREFIX_ . 'josraeditapedidos_log` WHERE id_order = ' . (int) $idOrder . ' AND tipo = \'edicion\' AND deshecho = 0 ORDER BY id_log DESC LIMIT 1');
        if ($log && abs((float) $log[0]['total_antes'] - (float) $order->total_paid) >= 0.01) {
            $tot[] = array($t['antes'], (float) $log[0]['total_antes']);
        }
        $tot[] = array($t['total'], (float) $order->total_paid);
        $pend = round((float) $order->total_paid - (float) $order->getTotalPaid(), 2);
        if ($pend >= 0.01) {
            $tot[] = array($t['pend'], $pend);
        } elseif ($pend <= -0.01) {
            $tot[] = array($t['dev'], -$pend);
        }
        $thtml = '';
        $ttxt = '';
        foreach ($tot as $x) {
            $imp = JosraeditapedidosMotor::formatear($x[1], $moneda);
            $thtml .= self::fila($x[0], $imp, $x[0] === $t['total']);
            $ttxt .= $x[0] . ': ' . $imp . "\n";
        }

        $ok = Mail::Send(
            (int) $order->id_lang,
            'pedido_modificado',
            sprintf($t['asunto'], $order->reference),
            array(
                '{firstname}' => $cliente->firstname,
                '{lastname}' => $cliente->lastname,
                '{order_name}' => $order->reference,
                '{mensaje_html}' => $mensaje !== '' ? '<p>' . nl2br(htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8')) . '</p>' : '',
                '{mensaje_txt}' => $mensaje,
                '{productos_html}' => $html,
                '{productos_txt}' => $txt,
                '{totales_html}' => $thtml,
                '{totales_txt}' => $ttxt,
            ),
            $cliente->email,
            $cliente->firstname . ' ' . $cliente->lastname,
            null,
            null,
            null,
            null,
            _PS_MODULE_DIR_ . 'josraeditapedidos/mails/',
            false,
            (int) $order->id_shop
        );
        if (!$ok) {
            throw new Exception('PrestaShop no ha podido enviar el correo a ' . $cliente->email . '. Revisa Parámetros avanzados > Correo electrónico.');
        }
        JosraeditapedidosHistorial::apuntar($idOrder, 'correo', 'Correo enviado a ' . $cliente->email . ($mensaje !== '' ? ":\n" . $mensaje : '.'));
    }

    protected static function isoTienda()
    {
        return Tools::strtolower((string) Language::getIsoById((int) Configuration::get('PS_LANG_DEFAULT')));
    }

    protected static function fila($a, $b, $fuerte = false)
    {
        $e = 'padding:7px 10px;border-bottom:1px solid #e5e5e5;' . ($fuerte ? 'font-weight:bold;' : '');

        return '<tr><td style="' . $e . '">' . htmlspecialchars($a, ENT_QUOTES, 'UTF-8') . '</td><td style="' . $e . 'text-align:right;white-space:nowrap;">' . htmlspecialchars($b, ENT_QUOTES, 'UTF-8') . '</td></tr>';
    }
}

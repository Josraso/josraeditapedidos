<?php
/**
 * Datos que necesita la pantalla del editor y búsquedas de productos y clientes.
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class JosraeditapedidosDatos
{
    public static function pedido(JosraeditapedidosMotor $m)
    {
        $o = $m->order;
        $f = $m->copia['orders'][0];
        $idLang = (int) Context::getContext()->language->id;
        $cliente = new Customer((int) $o->id_customer);
        $claves = $m->clavesDeLineas();
        // Antes que las opciones: puede añadir el impuesto del transportista a la lista
        $claveEnvio = $m->claveEnvio();
        $iva = $m->opcionesIva();

        $lineas = array();
        foreach ($m->copia['order_detail'] as $d) {
            $dto = (float) $d['reduction_percent'];
            $te = (float) $d['unit_price_tax_excl'];
            $lineas[] = array(
                'id' => (int) $d['id_order_detail'],
                'id_product' => (int) $d['product_id'],
                'nombre' => $d['product_name'],
                'ref' => (string) $d['product_reference'],
                'ref_prov' => (string) $d['product_supplier_reference'],
                'peso' => (float) $d['product_weight'],
                'cant' => (int) $d['product_quantity'],
                'gastadas' => max((int) $d['product_quantity_refunded'], (int) $d['product_quantity_return']),
                'dto' => $dto,
                'base' => round($dto > 0 && $dto < 100 ? $te / (1 - $dto / 100) : ($dto >= 100 ? (float) $d['product_price'] : $te), 6),
                'final' => (float) $d['unit_price_tax_incl'],
                'te' => $te,
                'tot_te' => (float) $d['total_price_tax_excl'],
                'tot_ti' => (float) $d['total_price_tax_incl'],
                'eco' => (float) $d['ecotax'],
                'eco_tasa' => (float) $d['ecotax_tax_rate'],
                'iva' => $claves[(int) $d['id_order_detail']],
                'personalizado' => (int) $d['id_customization'],
                'stock' => (int) StockAvailable::getQuantityAvailableByProduct((int) $d['product_id'], (int) $d['product_attribute_id'], (int) $d['id_shop']),
            );
        }

        $descuentos = array();
        foreach ($m->copia['order_cart_rule'] as $r) {
            if (empty($r['deleted'])) {
                $descuentos[] = array('id' => (int) $r['id_order_cart_rule'], 'nombre' => $r['name'], 'valor' => (float) $r['value'], 'envio_gratis' => (int) $r['free_shipping']);
            }
        }

        $pagos = array();
        foreach ($m->copia['order_payment'] as $x) {
            $mon = (int) $x['id_currency'] === (int) $o->id_currency ? null : new Currency((int) $x['id_currency']);
            $pagos[] = array(
                'id' => (int) $x['id_order_payment'], 'fecha' => self::local($x['date_add']), 'metodo' => $x['payment_method'],
                'trans' => (string) $x['transaction_id'], 'importe' => round((float) $x['amount'], 2),
                'moneda' => $mon ? $mon->iso_code : '',
                'factor' => $mon && (float) $x['conversion_rate'] ? (float) $o->conversion_rate / (float) $x['conversion_rate'] : 1,
            );
        }

        $env = $m->filaEnvio();
        $estados = array();
        foreach (OrderState::getOrderStates($idLang) as $e) {
            if (empty($e['deleted']) || (int) $e['id_order_state'] === (int) $o->current_state) {
                $estados[] = array('id' => (int) $e['id_order_state'], 'nombre' => $e['name'], 'color' => $e['color']);
            }
        }

        return array(
            'id' => (int) $o->id,
            'sello' => JosraeditapedidosHistorial::huella($m->copia),
            'iso' => $m->moneda->iso_code,
            'dec' => $m->dec,
            'round_type' => (int) $o->round_type,
            'referencia' => $o->reference,
            'fecha' => self::local($f['date_add']),
            'fecha_txt' => date('d/m/Y H:i', strtotime($f['date_add'])),
            'estado' => (int) $o->current_state,
            'cliente' => self::cliente($cliente),
            'forma_pago' => $o->payment,
            'modulo_pago' => $o->module,
            'modulos_pago' => self::modulosPago($o->module),
            'dir_envio' => (int) $o->id_address_delivery,
            'dir_factura' => (int) $o->id_address_invoice,
            'direcciones' => self::direcciones((int) $o->id_customer, array((int) $o->id_address_delivery, (int) $o->id_address_invoice)),
            'paises' => self::paises($idLang),
            'nota' => $m->nota(),
            'iva' => array_values($iva),
            'lineas' => $lineas,
            'descuentos' => $descuentos,
            'pagos' => $pagos,
            'envio' => array(
                'id_carrier' => (int) $o->id_carrier,
                'te' => $env ? (float) $env['shipping_cost_tax_excl'] : (float) $o->total_shipping_tax_excl,
                'ti' => $env ? (float) $env['shipping_cost_tax_incl'] : (float) $o->total_shipping_tax_incl,
                'iva' => $claveEnvio,
                'peso' => $env ? (float) $env['weight'] : 0,
                'seguimiento' => $env ? (string) $env['tracking_number'] : '',
                'fecha' => $env ? self::local($env['date_add']) : '',
                'varios' => count($m->copia['order_carrier']) > 1 ? 1 : 0,
            ),
            'transportistas' => self::transportistas($m, $idLang),
            'envoltorio' => array(
                'te' => (float) $o->total_wrapping_tax_excl, 'ti' => (float) $o->total_wrapping_tax_incl,
                'factor' => 1 + (float) TaxManagerFactory::getManager($m->direccionFiscal(), (int) Configuration::get('PS_GIFT_WRAPPING_TAX_RULES_GROUP'))->getTaxCalculator()->getTotalRate() / 100,
            ),
            'totales' => array(
                'prod_te' => (float) $o->total_products, 'prod_ti' => (float) $o->total_products_wt,
                'envio_te' => (float) $o->total_shipping_tax_excl, 'envio_ti' => (float) $o->total_shipping_tax_incl,
                'envol_te' => (float) $o->total_wrapping_tax_excl, 'envol_ti' => (float) $o->total_wrapping_tax_incl,
                'dto_te' => (float) $o->total_discounts_tax_excl, 'dto_ti' => (float) $o->total_discounts_tax_incl,
                'total_te' => (float) $o->total_paid_tax_excl, 'total' => (float) $o->total_paid_tax_incl,
            ),
            'documentos' => self::documentos($m, $idLang),
            'factura' => array(
                'tiene' => $m->facturas() ? 1 : 0,
                'activas' => Configuration::get('PS_INVOICE') ? 1 : 0,
                'siguiente' => JosraeditapedidosFacturas::siguiente((int) $o->id_shop),
                'libres' => JosraeditapedidosFacturas::getLibres(),
                'ahora' => date('Y-m-d\TH:i'),
            ),
            'estados' => $estados,
            'historial_estados' => self::historialEstados((int) $o->id, $idLang),
            'historial' => JosraeditapedidosHistorial::lista((int) $o->id),
            'fs' => $m->albaranFs(),
            'mueve_stock' => $m->mueveStock() ? 1 : 0,
            'stock_defecto' => (int) Configuration::getGlobalValue('JOSRAEDITAPEDIDOS_STOCK'),
            'url_ficha' => Context::getContext()->link->getAdminLink('AdminOrders', true, array(), array('id_order' => (int) $o->id, 'vieworder' => 1)),
        );
    }

    /** Formato que entiende <input type="datetime-local"> */
    public static function local($fecha)
    {
        $t = strtotime((string) $fecha);

        return $t && $t > 0 ? date('Y-m-d\TH:i', $t) : '';
    }

    public static function cliente($c)
    {
        return array('id' => (int) $c->id, 'nombre' => trim($c->firstname . ' ' . $c->lastname), 'email' => (string) $c->email, 'empresa' => (string) $c->company);
    }

    protected static function modulosPago($actual)
    {
        $r = array();
        foreach (PaymentModule::getInstalledPaymentModules() as $x) {
            $r[] = $x['name'];
        }
        if ($actual && !in_array($actual, $r, true)) {
            $r[] = $actual;
        }

        return $r;
    }

    /** Direcciones del cliente (y las que ya usa el pedido, aunque estén borradas) */
    public static function direcciones($idCustomer, array $ademas = array())
    {
        $cols = JosraeditapedidosMotor::camposDireccion();
        $ids = implode(',', array_map('intval', $ademas ? $ademas : array(0)));

        return JosraeditapedidosHistorial::filas('SELECT a.id_address AS id, a.alias, a.id_customer, a.' . implode(', a.', $cols) . ', cl.name AS pais, s.name AS provincia
            FROM `' . _DB_PREFIX_ . 'address` a
            LEFT JOIN `' . _DB_PREFIX_ . 'country_lang` cl ON cl.id_country = a.id_country AND cl.id_lang = ' . (int) Context::getContext()->language->id . '
            LEFT JOIN `' . _DB_PREFIX_ . 'state` s ON s.id_state = a.id_state
            WHERE (a.id_customer = ' . (int) $idCustomer . ' AND a.deleted = 0) OR a.id_address IN (' . $ids . ')
            ORDER BY a.id_address');
    }

    protected static function paises($idLang)
    {
        $estados = array();
        foreach (JosraeditapedidosHistorial::filas('SELECT id_state, id_country, name FROM `' . _DB_PREFIX_ . 'state` WHERE active = 1 ORDER BY name') as $s) {
            $estados[(int) $s['id_country']][] = array((int) $s['id_state'], $s['name']);
        }
        $r = array();
        foreach (JosraeditapedidosHistorial::filas('SELECT c.id_country, c.contains_states, cl.name FROM `' . _DB_PREFIX_ . 'country` c
            INNER JOIN `' . _DB_PREFIX_ . 'country_lang` cl ON cl.id_country = c.id_country AND cl.id_lang = ' . (int) $idLang . ' WHERE c.active = 1 ORDER BY cl.name') as $c) {
            $id = (int) $c['id_country'];
            $r[] = array('id' => $id, 'nombre' => $c['name'], 'provincias' => (int) $c['contains_states'] && isset($estados[$id]) ? $estados[$id] : array());
        }

        return $r;
    }

    protected static function transportistas($m, $idLang)
    {
        $r = array();
        $visto = false;
        foreach (Carrier::getCarriers($idLang, true, false, false, null, Carrier::ALL_CARRIERS) as $c) {
            $visto = $visto || (int) $c['id_carrier'] === (int) $m->order->id_carrier;
            $r[] = array('id' => (int) $c['id_carrier'], 'nombre' => $c['name']);
        }
        if (!$visto && (int) $m->order->id_carrier) {
            // Versión anterior del transportista: PrestaShop crea un id nuevo cada vez que se edita
            $c = new Carrier((int) $m->order->id_carrier);
            $r[] = array('id' => (int) $m->order->id_carrier, 'nombre' => ($c->name ? $c->name : 'Transportista ' . (int) $m->order->id_carrier) . ' (el del pedido)');
        }

        return $r;
    }

    protected static function documentos($m, $idLang)
    {
        $link = Context::getContext()->link;
        $r = array();
        foreach ($m->copia['order_invoice'] as $f) {
            $inv = new OrderInvoice((int) $f['id_order_invoice']);
            if ((int) $f['number']) {
                $r[] = array('tipo' => 'factura', 'id' => (int) $f['id_order_invoice'], 'numero' => (int) $f['number'],
                    'nombre' => 'Factura ' . $inv->getInvoiceNumberFormatted($idLang, (int) $m->order->id_shop),
                    'fecha' => date('d/m/Y', strtotime($f['date_add'])), 'importe' => (float) $f['total_paid_tax_incl'],
                    'url' => $link->getAdminLink('AdminPdf', true, array(), array('submitAction' => 'generateInvoicePDF', 'id_order_invoice' => (int) $f['id_order_invoice'])));
            }
            if ((int) $f['delivery_number']) {
                $r[] = array('tipo' => 'albaran', 'id' => (int) $f['id_order_invoice'], 'numero' => (int) $f['delivery_number'],
                    'nombre' => 'Albarán ' . Configuration::get('PS_DELIVERY_PREFIX', $idLang, null, (int) $m->order->id_shop) . sprintf('%06d', (int) $f['delivery_number']),
                    'fecha' => date('d/m/Y', strtotime($f['delivery_date'])), 'importe' => null,
                    'url' => $link->getAdminLink('AdminPdf', true, array(), array('submitAction' => 'generateDeliverySlipPDF', 'id_order_invoice' => (int) $f['id_order_invoice'])));
            }
        }
        foreach ($m->copia['order_slip'] as $s) {
            $r[] = array('tipo' => 'abono', 'id' => (int) $s['id_order_slip'], 'numero' => (int) $s['id_order_slip'],
                'nombre' => 'Abono ' . Configuration::get('PS_CREDIT_SLIP_PREFIX', $idLang, null, (int) $m->order->id_shop) . sprintf('%06d', (int) $s['id_order_slip']),
                'fecha' => date('d/m/Y', strtotime($s['date_add'])), 'importe' => (float) $s['total_products_tax_incl'] + (float) $s['total_shipping_tax_incl'],
                'url' => $link->getAdminLink('AdminPdf', true, array(), array('submitAction' => 'generateOrderSlipPDF', 'id_order_slip' => (int) $s['id_order_slip'])));
        }

        return $r;
    }

    protected static function historialEstados($idOrder, $idLang)
    {
        $r = JosraeditapedidosHistorial::filas('SELECT h.id_order_history AS id, h.date_add, osl.name AS nombre, os.color, CONCAT(e.firstname, \' \', e.lastname) AS empleado
            FROM `' . _DB_PREFIX_ . 'order_history` h
            LEFT JOIN `' . _DB_PREFIX_ . 'order_state` os ON os.id_order_state = h.id_order_state
            LEFT JOIN `' . _DB_PREFIX_ . 'order_state_lang` osl ON osl.id_order_state = h.id_order_state AND osl.id_lang = ' . (int) $idLang . '
            LEFT JOIN `' . _DB_PREFIX_ . 'employee` e ON e.id_employee = h.id_employee
            WHERE h.id_order = ' . (int) $idOrder . ' ORDER BY h.date_add DESC, h.id_order_history DESC');
        foreach ($r as &$h) {
            $h['fecha'] = date('d/m/Y H:i', strtotime($h['date_add']));
        }

        return $r;
    }

    /* ------------------------------ Búsquedas ------------------------------ */

    protected static function como($q)
    {
        return '\'%' . pSQL(str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $q)) . '%\'';
    }

    public static function buscarProducto($q, $idShop)
    {
        $p = _DB_PREFIX_;
        $idLang = (int) Context::getContext()->language->id;
        $como = self::como($q);
        $r = JosraeditapedidosHistorial::filas('SELECT p.id_product, pl.name, p.reference, ps.active
            FROM `' . $p . 'product` p
            INNER JOIN `' . $p . 'product_shop` ps ON ps.id_product = p.id_product AND ps.id_shop = ' . (int) $idShop . '
            INNER JOIN `' . $p . 'product_lang` pl ON pl.id_product = p.id_product AND pl.id_lang = ' . $idLang . ' AND pl.id_shop = ' . (int) $idShop . '
            WHERE ' . (ctype_digit($q) ? 'p.id_product = ' . (int) $q . ' OR ' : '') . 'pl.name LIKE ' . $como . ' OR p.reference LIKE ' . $como . ' OR p.ean13 LIKE ' . $como . '
                OR EXISTS (SELECT 1 FROM `' . $p . 'product_attribute` pa WHERE pa.id_product = p.id_product AND (pa.reference LIKE ' . $como . ' OR pa.ean13 LIKE ' . $como . '))
            ORDER BY ps.active DESC, pl.name LIMIT 20');
        $res = array();
        foreach ($r as $x) {
            $id = (int) $x['id_product'];
            $combs = JosraeditapedidosHistorial::filas('SELECT pa.id_product_attribute AS id, pa.reference,
                    GROUP_CONCAT(CONCAT(agl.name, \': \', al.name) ORDER BY agl.id_attribute_group SEPARATOR \', \') AS nombre
                FROM `' . $p . 'product_attribute` pa
                INNER JOIN `' . $p . 'product_attribute_shop` pas ON pas.id_product_attribute = pa.id_product_attribute AND pas.id_shop = ' . (int) $idShop . '
                INNER JOIN `' . $p . 'product_attribute_combination` pac ON pac.id_product_attribute = pa.id_product_attribute
                INNER JOIN `' . $p . 'attribute` a ON a.id_attribute = pac.id_attribute
                INNER JOIN `' . $p . 'attribute_lang` al ON al.id_attribute = a.id_attribute AND al.id_lang = ' . $idLang . '
                INNER JOIN `' . $p . 'attribute_group_lang` agl ON agl.id_attribute_group = a.id_attribute_group AND agl.id_lang = ' . $idLang . '
                WHERE pa.id_product = ' . $id . ' GROUP BY pa.id_product_attribute, pa.reference ORDER BY pa.id_product_attribute LIMIT 100');
            foreach ($combs ? $combs : array(array('id' => 0, 'reference' => $x['reference'], 'nombre' => '')) as $c) {
                $res[] = array(
                    'id' => $id, 'id_attr' => (int) $c['id'],
                    'nombre' => $x['name'] . ($c['nombre'] ? ' (' . $c['nombre'] . ')' : ''),
                    'ref' => $c['reference'] ? $c['reference'] : (string) $x['reference'],
                    'activo' => (int) $x['active'],
                    'stock' => (int) StockAvailable::getQuantityAvailableByProduct($id, (int) $c['id'], (int) $idShop),
                );
            }
            if (count($res) >= 60) {
                break;
            }
        }

        return $res;
    }

    /** Línea nueva con el precio y los impuestos que le tocarían a este cliente */
    public static function infoProducto(JosraeditapedidosMotor $m, $idProduct, $idAttr, $nombre)
    {
        $prod = new Product((int) $idProduct, false, (int) $m->order->id_lang, (int) $m->order->id_shop);
        if (!Validate::isLoadedObject($prod)) {
            throw new Exception('Ese producto ya no existe.');
        }
        $comb = $idAttr ? new Combination((int) $idAttr) : null;
        $grupo = (int) Product::getIdTaxRulesGroupByIdProduct((int) $idProduct);
        $calc = TaxManagerFactory::getManager($m->direccionFiscal(), $grupo)->getTaxCalculator();
        $clave = Configuration::get('PS_TAX') ? $m->claveDeCalculadora($calc) : '0';
        $op = $m->opcionesIva();
        $te = $m->precioCatalogo($idProduct, $idAttr, 1);
        $eco = 0.0;
        $ecoTasa = 0.0;
        if (Configuration::get('PS_USE_ECOTAX') && (float) $prod->ecotax > 0) {
            $eco = (float) Tools::convertPrice((float) $prod->ecotax, $m->moneda);
            $ecoTasa = (float) Tax::getProductEcotaxRate((int) $m->direccionFiscal()->id);
        }
        $precio = JosraeditapedidosMotor::precio('base', $te, 0, $m->calculadora($clave), $eco, $ecoTasa);
        $refProv = (string) ProductSupplier::getProductSupplierReference((int) $idProduct, (int) $idAttr, (int) $prod->id_supplier);

        return array(
            'linea' => array(
                'id' => 0, 'id_product' => (int) $idProduct, 'id_attr' => (int) $idAttr, 'nombre' => $nombre ? $nombre : $prod->name,
                'ref' => (string) ($comb && $comb->reference ? $comb->reference : $prod->reference),
                'ref_prov' => $refProv,
                'peso' => (float) $prod->weight + ($comb ? (float) $comb->weight : 0),
                'cant' => 1, 'gastadas' => 0, 'dto' => 0, 'base' => $precio['base'], 'final' => $precio['ti'], 'te' => $precio['te'],
                'eco' => $eco, 'eco_tasa' => $ecoTasa, 'iva' => $clave, 'personalizado' => 0,
                'stock' => (int) StockAvailable::getQuantityAvailableByProduct((int) $idProduct, (int) $idAttr, (int) $m->order->id_shop),
            ),
            'iva' => $op[$clave],
        );
    }

    public static function buscarCliente($q)
    {
        $como = self::como($q);
        $r = JosraeditapedidosHistorial::filas('SELECT id_customer, firstname, lastname, email, company FROM `' . _DB_PREFIX_ . 'customer`
            WHERE deleted = 0 AND (' . (ctype_digit($q) ? 'id_customer = ' . (int) $q . ' OR ' : '') . 'email LIKE ' . $como . ' OR company LIKE ' . $como . '
                OR CONCAT(firstname, \' \', lastname) LIKE ' . $como . ') ORDER BY lastname, firstname LIMIT 20');
        $res = array();
        foreach ($r as $c) {
            $res[] = array('id' => (int) $c['id_customer'], 'nombre' => $c['firstname'] . ' ' . $c['lastname'], 'email' => $c['email'], 'empresa' => (string) $c['company']);
        }

        return $res;
    }

    /** Tarifa del transportista para el carrito guardado del pedido */
    public static function porte(JosraeditapedidosMotor $m, $idCarrier)
    {
        $calc = $m->calculadoraTransportista($idCarrier);
        $clave = $m->claveDeCalculadora($calc);
        $te = Context::getContext()->cart->getPackageShippingCost((int) $idCarrier, false);
        if ($te === false) {
            throw new Exception('Ese transportista no da precio para este pedido (zona, peso o importe fuera de sus rangos). Escribe el importe a mano.');
        }
        $op = $m->opcionesIva();

        return array('te' => $m->red((float) $te), 'ti' => $m->red((float) $te * (1 + (float) $calc->getTotalRate() / 100)), 'iva' => $op[$clave]);
    }
}

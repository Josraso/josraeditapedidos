<?php
/**
 * Motor de edición: compara lo que llega de la pantalla con lo que hay en la
 * base de datos, calcula los totales nuevos (plan) y, si se confirma, lo guarda.
 *
 * Solo recalcula lo que de verdad ha cambiado: las líneas que no se tocan
 * conservan sus importes al céntimo.
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class JosraeditapedidosMotor
{
    /** @var Order */
    public $order;
    /** @var array filas actuales del pedido */
    public $copia;
    /** @var Currency */
    public $moneda;
    /** @var int decimales de la moneda */
    public $dec;

    protected $ctx;
    protected $opcionesIva;

    public function __construct($idOrder)
    {
        $this->copia = JosraeditapedidosHistorial::copia((int) $idOrder);
        $this->order = new Order((int) $idOrder);
        $this->moneda = new Currency((int) $this->order->id_currency);
        $this->dec = 2;
        if (isset($this->moneda->precision)) {
            $this->dec = (int) $this->moneda->precision;
            if ($this->dec > 3) {
                // 6 es el valor por defecto de la columna: moneda sin decimales configurados
                $this->dec = 2;
            }
        } elseif (isset($this->moneda->decimals)) {
            $this->dec = (int) $this->moneda->decimals ? 2 : 0;
        }

        // Precios, impuestos y stock se calculan como si el cliente estuviera en su tienda
        $this->ctx = Context::getContext();
        if (Shop::isFeatureActive()) {
            Shop::setContext(Shop::CONTEXT_SHOP, (int) $this->order->id_shop);
        }
        $this->ctx->shop = new Shop((int) $this->order->id_shop);
        $this->ctx->currency = $this->moneda;
        $this->ctx->customer = new Customer((int) $this->order->id_customer);
        $this->ctx->cart = new Cart((int) $this->order->id_cart);
    }

    /* ------------------------------ Utilidades ------------------------------ */

    /** Admite 12.50, 12,50 y 1.234,56 */
    public static function num($v)
    {
        $v = trim(str_replace(array(' ', "\xc2\xa0"), '', (string) $v));
        if (strpos($v, ',') !== false) {
            $v = str_replace(',', '.', str_replace('.', '', $v));
        }
        if ($v === '') {
            return 0.0;
        }
        if (!is_numeric($v)) {
            throw new Exception('«' . $v . '» no es un número válido.');
        }

        return (float) $v;
    }

    public function red($n)
    {
        return (float) Tools::ps_round($n, $this->dec, (int) $this->order->round_mode ? (int) $this->order->round_mode : null);
    }

    public function dinero($n)
    {
        return self::formatear($n, $this->moneda);
    }

    public static function formatear($n, $moneda)
    {
        $signo = isset($moneda->symbol) && $moneda->symbol ? $moneda->symbol : (isset($moneda->sign) && $moneda->sign ? $moneda->sign : $moneda->iso_code);
        if (is_array($signo)) {
            $signo = reset($signo);
        }

        return number_format((float) $n, 2, ',', '.') . ' ' . $signo;
    }

    /** Mismo texto, sin contar espacios de más (los campos de la pantalla no los conservan) */
    protected function igual($a, $b)
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $a)) === trim(preg_replace('/\s+/u', ' ', (string) $b));
    }

    protected function distinto($a, $b)
    {
        return abs((float) $a - (float) $b) >= 0.0000005;
    }

    /** Dirección que manda para los impuestos */
    public function direccionFiscal()
    {
        $campo = Configuration::get('PS_TAX_ADDRESS_TYPE');

        return new Address((int) $this->order->{$campo ? $campo : 'id_address_delivery'});
    }

    /** ¿Los productos del pedido están descontados del stock ahora mismo? */
    public function mueveStock()
    {
        return Configuration::get('PS_STOCK_MANAGEMENT')
            && !in_array((int) $this->order->current_state, array((int) Configuration::get('PS_OS_CANCELED'), (int) Configuration::get('PS_OS_ERROR')), true);
    }

    /* ------------------------------ Impuestos ------------------------------ */

    protected function nombreImpuesto($idTax)
    {
        static $cache = array();
        if (!isset($cache[$idTax])) {
            $t = new Tax((int) $idTax);
            $nombre = is_array($t->name) ? (isset($t->name[$this->ctx->language->id]) ? $t->name[$this->ctx->language->id] : reset($t->name)) : $t->name;
            $cache[$idTax] = $nombre ? $nombre : (float) $t->rate . ' %';
        }

        return $cache[$idTax];
    }

    protected static function clave(array $ids, $metodo)
    {
        return implode('-', array_map('intval', $ids)) . ':' . (count($ids) > 1 ? (int) $metodo : 1);
    }

    /** Calculadora a partir de una clave «idTax-idTax:método» o «0» (sin impuestos) */
    public function calculadora($clave)
    {
        if ($clave === '0' || $clave === '') {
            return new TaxCalculator(array(), TaxCalculator::COMBINE_METHOD);
        }
        if (!preg_match('/^(\d+(?:-\d+)*):([12])$/', $clave, $m)) {
            throw new Exception('Impuesto no válido.');
        }
        $taxes = array();
        foreach (explode('-', $m[1]) as $id) {
            $t = new Tax((int) $id);
            if (!Validate::isLoadedObject($t)) {
                throw new Exception('El impuesto ' . (int) $id . ' ya no existe en la tienda.');
            }
            $taxes[] = $t;
        }

        return new TaxCalculator($taxes, (int) $m[2]);
    }

    public function idsDeClave($clave)
    {
        $p = explode(':', $clave);

        return $p[0] === '' || $p[0] === '0' ? array() : array_map('intval', explode('-', $p[0]));
    }

    protected function anadirOpcion(array &$op, array $ids, $metodo, $grupo)
    {
        if (!$ids) {
            return;
        }
        $clave = self::clave($ids, $metodo);
        if (isset($op[$clave])) {
            if ($grupo && !$op[$clave]['grupo']) {
                $op[$clave]['grupo'] = (int) $grupo;
            }

            return;
        }
        try {
            $tasa = (float) $this->calculadora($clave)->getTotalRate();
        } catch (Exception $e) {
            return;
        }
        $nombres = array();
        foreach ($ids as $id) {
            $nombres[] = $this->nombreImpuesto($id);
        }
        $op[$clave] = array(
            'clave' => $clave,
            'tasa' => $tasa,
            'grupo' => (int) $grupo,
            'nombre' => implode(' + ', $nombres) . (count($ids) > 1 ? ' (' . str_replace('.', ',', (string) round($tasa, 3)) . ' %)' : ''),
        );
    }

    /**
     * Impuestos que se pueden elegir: los de las reglas de la tienda para la dirección y el
     * cliente del pedido (con recargo si le toca), los sueltos activos y las combinaciones
     * IVA + recargo que ya se usan en la tienda.
     */
    public function opcionesIva()
    {
        if ($this->opcionesIva !== null) {
            return $this->opcionesIva;
        }
        $op = array('0' => array('clave' => '0', 'tasa' => 0.0, 'grupo' => 0, 'nombre' => 'Sin impuestos'));
        $dir = $this->direccionFiscal();
        foreach (TaxRulesGroup::getTaxRulesGroups(true) as $g) {
            try {
                $calc = TaxManagerFactory::getManager($dir, (int) $g['id_tax_rules_group'])->getTaxCalculator();
            } catch (Exception $e) {
                continue;
            }
            $ids = array();
            foreach ($calc->taxes as $t) {
                $ids[] = (int) $t->id;
            }
            $this->anadirOpcion($op, $ids, (int) $calc->computation_method, (int) $g['id_tax_rules_group']);
        }
        foreach ($this->clavesDeLineas() as $clave) {
            $this->anadirOpcion($op, $this->idsDeClave($clave), (int) Tools::substr($clave, -1), 0);
        }
        $r = JosraeditapedidosHistorial::filas('SELECT DISTINCT ids, metodo FROM (
                SELECT GROUP_CONCAT(t.id_tax ORDER BY t.id_tax) AS ids, MAX(d.tax_computation_method) AS metodo, COUNT(*) AS n
                FROM `' . _DB_PREFIX_ . 'order_detail_tax` t
                INNER JOIN `' . _DB_PREFIX_ . 'order_detail` d ON d.id_order_detail = t.id_order_detail
                WHERE t.id_order_detail + 3000 > (SELECT MAX(id_order_detail) FROM `' . _DB_PREFIX_ . 'order_detail`)
                GROUP BY t.id_order_detail HAVING n > 1
            ) x');
        foreach ($r as $f) {
            $ids = array_map('intval', explode(',', $f['ids']));
            if (count($ids) === count(array_unique($ids))) {
                $this->anadirOpcion($op, $ids, (int) $f['metodo'] === 2 ? 2 : 1, 0);
            }
        }
        foreach (Tax::getTaxes((int) $this->ctx->language->id, true) as $t) {
            $this->anadirOpcion($op, array((int) $t['id_tax']), 1, 0);
        }

        return $this->opcionesIva = $op;
    }

    /** id_order_detail => clave de impuestos que tiene guardada */
    public function clavesDeLineas()
    {
        $ids = array();
        foreach ($this->copia['order_detail_tax'] as $t) {
            if ((int) $t['id_tax']) {
                $ids[(int) $t['id_order_detail']][] = (int) $t['id_tax'];
            }
        }
        $claves = array();
        foreach ($this->copia['order_detail'] as $d) {
            $id = (int) $d['id_order_detail'];
            $claves[$id] = isset($ids[$id]) ? self::clave(array_unique($ids[$id]), (int) $d['tax_computation_method'] === 2 ? 2 : 1) : '0';
        }

        return $claves;
    }

    /** Clave del impuesto del envío: la que cuadra con el tipo guardado en el pedido */
    public function claveEnvio()
    {
        $tasa = (float) $this->order->carrier_tax_rate;
        $te = (float) $this->order->total_shipping_tax_excl;
        if (!$tasa && $te > 0) {
            $tasa = round(((float) $this->order->total_shipping_tax_incl / $te - 1) * 100, 1);
        }
        if ((int) $this->order->id_carrier) {
            $calc = $this->calculadoraTransportista((int) $this->order->id_carrier);
            if (abs((float) $calc->getTotalRate() - $tasa) < 0.06) {
                return $this->claveDeCalculadora($calc);
            }
        }
        if (!$tasa) {
            return '0';
        }
        foreach ($this->opcionesIva() as $o) {
            if (abs($o['tasa'] - $tasa) < 0.06) {
                return $o['clave'];
            }
        }

        return '0';
    }

    public function calculadoraTransportista($idCarrier)
    {
        $c = new Carrier((int) $idCarrier);
        if (!Validate::isLoadedObject($c)) {
            return $this->calculadora('0');
        }

        return $c->getTaxCalculator($this->direccionFiscal());
    }

    public function claveDeCalculadora($calc)
    {
        $ids = array();
        foreach (isset($calc->taxes) && is_array($calc->taxes) ? $calc->taxes : array() as $t) {
            if ((int) $t->id) {
                $ids[] = (int) $t->id;
            }
        }
        if (!$ids) {
            return '0';
        }
        $this->opcionesIva();
        $this->anadirOpcion($this->opcionesIva, $ids, (int) $calc->computation_method, 0);

        return self::clave($ids, (int) $calc->computation_method);
    }

    /* ------------------------------ Precios ------------------------------ */

    /**
     * Precio unitario final a partir de lo escrito.
     * modo 'base': precio sin impuestos antes del descuento. modo 'final': precio con impuestos ya descontado.
     * La ecotasa va dentro del precio pero tiene su propio impuesto.
     */
    public static function precio($modo, $valor, $dto, $calc, $eco, $ecoTasa)
    {
        if ($dto < 0 || $dto > 100) {
            throw new Exception('El descuento tiene que estar entre 0 y 100.');
        }
        $f = 1 + (float) $calc->getTotalRate() / 100;
        $fe = 1 + $ecoTasa / 100;
        if ($modo === 'final') {
            if ($dto >= 100 && $valor > 0) {
                throw new Exception('Con un descuento del 100 % el precio final tiene que ser 0.');
            }
            $ti = $valor;
            $te = ($ti - $eco * $fe) / $f + $eco;
            $base = $dto >= 100 ? 0 : $te / (1 - $dto / 100);
        } else {
            $base = $valor;
            $te = $base * (1 - $dto / 100);
            $ecoReal = $te > 0 ? $eco : 0;
            $ti = ($te - $ecoReal) * $f + $ecoReal * $fe;
        }

        return array('base' => round($base, 6), 'te' => round($te, 6), 'ti' => round($ti, 6));
    }

    /** Total de línea con el mismo tipo de redondeo con el que se hizo el pedido */
    protected function totalLinea($unidad, $cantidad)
    {
        switch ((int) $this->order->round_type) {
            case Order::ROUND_ITEM:
                return $this->red($unidad) * $cantidad;
            case Order::ROUND_TOTAL:
                return $unidad * $cantidad;
            default:
                return $this->red($unidad * $cantidad);
        }
    }

    /** Precio de catálogo para este cliente, moneda y cantidad (sin impuestos) */
    public function precioCatalogo($idProduct, $idAttr, $cantidad)
    {
        $sp = null;

        return (float) Product::getPriceStatic((int) $idProduct, false, $idAttr ? (int) $idAttr : null, 6, null, false, true, max(1, (int) $cantidad), false, (int) $this->order->id_customer, (int) $this->order->id_cart, (int) $this->direccionFiscal()->id, $sp, true, true, $this->ctx);
    }

    /* ------------------------------ Plan ------------------------------ */

    /** Calcula todo lo que cambiaría. No escribe nada. */
    public function plan(array $in)
    {
        $o = $this->copia['orders'][0];
        $p = array(
            'cambios' => array(), 'avisos' => array(), 'stock' => array(),
            'upd' => array(), 'iva' => array(), 'add' => array(), 'del' => array(),
            'orders' => array(), 'envio' => null, 'envoltorio' => null,
            'dto_upd' => array(), 'dto_add' => array(), 'dto_del' => array(),
            'pago_upd' => array(), 'pago_add' => array(), 'pago_del' => array(),
            'dir' => array(), 'cliente' => null, 'nota' => null, 'lineas_dinero' => false,
        );

        $this->planLineas($in, $p);
        $this->planTotales($in, $o, $p);
        $this->planPagos($in, $o, $p);
        $this->planDatos($in, $o, $p);

        if (!empty($in['stock'])) {
            if (!Configuration::get('PS_STOCK_MANAGEMENT')) {
                $p['stock'] = array();
            } elseif (!$this->mueveStock() && $p['stock']) {
                $p['stock'] = array();
                $p['avisos'][] = 'El stock no se mueve porque el pedido está cancelado o con error de pago: ya se devolvió al pasar a ese estado.';
            }
        } else {
            $p['stock'] = array();
        }
        foreach ($p['stock'] as $m) {
            if ($m[2] < 0) {
                $hay = (int) StockAvailable::getQuantityAvailableByProduct($m[0], $m[1], $m[3]);
                if ($hay + $m[2] < 0) {
                    $p['avisos'][] = 'El stock de «' . $m[4] . '» quedará en ' . ($hay + $m[2]) . '.';
                }
            }
        }
        if ($p['orders'] && $this->facturas()) {
            $p['avisos'][] = 'El pedido tiene factura (' . implode(', ', $this->facturas()) . '): se recalcula y conserva su número y su fecha.';
        }
        if (($p['orders'] || $p['upd'] || $p['cliente'] || $p['dir']) && $this->albaranFs()) {
            $p['avisos'][] = 'Este pedido ya tiene albarán en FacturaScripts (id ' . $this->albaranFs() . '): allí no se cambia solo, corrígelo también.';
        }

        return $p;
    }

    public function facturas()
    {
        $n = array();
        foreach ($this->copia['order_invoice'] as $f) {
            if ((int) $f['number']) {
                $n[] = (int) $f['number'];
            }
        }

        return $n;
    }

    /** Id del albarán de FacturaScripts si el importador lo guarda en el pedido */
    public function albaranFs()
    {
        $o = $this->copia['orders'][0];

        return !empty($o['idalbaran']) ? (int) $o['idalbaran'] : 0;
    }

    protected function planLineas(array $in, array &$p)
    {
        $filas = array();
        foreach ($this->copia['order_detail'] as $d) {
            $filas[(int) $d['id_order_detail']] = $d;
        }
        $claves = $this->clavesDeLineas();

        foreach (isset($in['borradas']) ? (array) $in['borradas'] : array() as $id) {
            $id = (int) $id;
            if (!isset($filas[$id])) {
                continue;
            }
            $d = $filas[$id];
            if ((int) $d['product_quantity_refunded'] || (int) $d['product_quantity_return']) {
                throw new Exception('No se puede quitar «' . $d['product_name'] . '» porque tiene unidades abonadas o devueltas. Borra antes el abono.');
            }
            $p['del'][] = $id;
            $p['lineas_dinero'] = true;
            $p['cambios'][] = 'Quitado: ' . (int) $d['product_quantity'] . ' × ' . $d['product_name'];
            $p['stock'][] = array((int) $d['product_id'], (int) $d['product_attribute_id'], (int) $d['product_quantity'] - (int) $d['product_quantity_reinjected'], (int) $d['id_shop'], $d['product_name']);
        }

        foreach (isset($in['lineas']) ? (array) $in['lineas'] : array() as $l) {
            $id = (int) $l['id'];
            if (!$id) {
                $p['add'][] = $this->planLineaNueva($l, $p);
                continue;
            }
            if (!isset($filas[$id])) {
                throw new Exception('Una de las líneas ya no existe en el pedido. Recarga la página.');
            }
            if (in_array($id, $p['del'], true)) {
                continue;
            }
            $d = $filas[$id];
            $f = array();
            $nombre = trim((string) $l['nombre']);
            if ($nombre === '') {
                throw new Exception('Hay una línea sin nombre de producto.');
            }
            $textos = array('product_name' => array($nombre, 'nombre'), 'product_reference' => array(trim((string) $l['ref']), 'referencia'), 'product_supplier_reference' => array(trim((string) $l['ref_prov']), 'referencia de proveedor'));
            foreach ($textos as $col => $t) {
                if (!$this->igual($t[0], $d[$col])) {
                    $this->medir('order_detail', $col, $t[0], $t[1]);
                    $f[$col] = $t[0];
                    $p['cambios'][] = $d['product_name'] . ': ' . $t[1] . ' «' . $d[$col] . '» → «' . $t[0] . '»';
                }
            }
            $peso = self::num($l['peso']);
            if ($this->distinto($peso, $d['product_weight'])) {
                if ($peso < 0) {
                    throw new Exception('El peso de «' . $nombre . '» no puede ser negativo.');
                }
                $f['product_weight'] = $peso;
                $p['cambios'][] = $nombre . ': peso ' . (float) $d['product_weight'] . ' → ' . $peso . ' kg';
            }

            $antes = (int) $d['product_quantity'];
            $cant = $this->cantidad($l['cant'], $nombre);
            $gastadas = max((int) $d['product_quantity_refunded'], (int) $d['product_quantity_return']);
            if ($cant < $gastadas) {
                throw new Exception('«' . $nombre . '» tiene ' . $gastadas . ' unidades abonadas o devueltas: la cantidad no puede ser menor.');
            }
            $te = (float) $d['unit_price_tax_excl'];
            $ti = (float) $d['unit_price_tax_incl'];
            $clave = (string) $l['iva'];
            $cambiaIva = $clave !== $claves[$id];
            if (!empty($l['precio']) || $cambiaIva) {
                $calc = $this->calculadora($clave);
                $dto = self::num($l['dto']);
                $precio = self::precio($l['modo'] === 'final' ? 'final' : 'base', self::num($l['modo'] === 'final' ? $l['final'] : $l['base']), $dto, $calc, (float) $d['ecotax'], (float) $d['ecotax_tax_rate']);
                if ($precio['te'] < 0 && $te >= 0) {
                    throw new Exception('El precio de «' . $nombre . '» no puede ser negativo.');
                }
                if ($this->distinto($precio['te'], $te) || $this->distinto($precio['ti'], $ti) || $this->distinto($dto, $d['reduction_percent']) || $cambiaIva) {
                    $f['product_price'] = $precio['base'];
                    $f['reduction_percent'] = $dto;
                    $f['reduction_amount'] = 0.0;
                    $f['reduction_amount_tax_incl'] = 0.0;
                    $f['reduction_amount_tax_excl'] = 0.0;
                    $f['unit_price_tax_excl'] = $precio['te'];
                    $f['unit_price_tax_incl'] = $precio['ti'];
                    if ($this->distinto($this->red($ti), $this->red($precio['ti'])) || $this->distinto($this->red($te), $this->red($precio['te']))) {
                        $p['cambios'][] = $nombre . ': precio ' . $this->dinero($ti) . ' → ' . $this->dinero($precio['ti']) . ' con impuestos';
                    }
                    if ($this->distinto($dto, $d['reduction_percent'])) {
                        $p['cambios'][] = $nombre . ': descuento ' . (float) $d['reduction_percent'] . ' % → ' . $dto . ' %';
                    }
                    $te = $precio['te'];
                    $ti = $precio['ti'];
                }
                if ($cambiaIva) {
                    $op = $this->opcionesIva();
                    $f['tax_rate'] = (float) $calc->getTotalRate();
                    $f['tax_computation_method'] = (int) $calc->computation_method;
                    if (isset($op[$clave]) && $op[$clave]['grupo']) {
                        $f['id_tax_rules_group'] = $op[$clave]['grupo'];
                    }
                    $p['iva'][$id] = $this->idsDeClave($clave);
                    $p['cambios'][] = $nombre . ': impuestos ' . (isset($op[$claves[$id]]) ? $op[$claves[$id]]['nombre'] : 'anteriores') . ' → ' . (isset($op[$clave]) ? $op[$clave]['nombre'] : $f['tax_rate'] . ' %');
                }
            }
            if ($cant !== $antes) {
                $f['product_quantity'] = $cant;
                $p['cambios'][] = $nombre . ': cantidad ' . $antes . ' → ' . $cant;
                $p['stock'][] = array((int) $d['product_id'], (int) $d['product_attribute_id'], $antes - $cant, (int) $d['id_shop'], $nombre);
            }
            if (isset($f['unit_price_tax_excl']) || isset($f['product_quantity'])) {
                $f['total_price_tax_excl'] = $this->totalLinea($te, $cant);
                $f['total_price_tax_incl'] = $this->totalLinea($ti, $cant);
                $p['lineas_dinero'] = true;
            }
            if ($f) {
                $p['upd'][$id] = $f;
            }
        }
        if (count($filas) - count($p['del']) + count($p['add']) < 1) {
            throw new Exception('El pedido no puede quedarse sin productos. Si quieres anularlo, cambia su estado a cancelado.');
        }
    }

    protected function cantidad($v, $nombre)
    {
        $n = self::num($v);
        if ($n < 1 || floor($n) != $n) {
            throw new Exception('La cantidad de «' . $nombre . '» tiene que ser un número entero de 1 o más. Para quitarlo, usa la papelera.');
        }

        return (int) $n;
    }

    /** Comprueba que un texto cabe en su columna, para no guardarlo cortado */
    protected function medir($tabla, $col, $texto, $que)
    {
        $tipo = JosraeditapedidosHistorial::hayColumna($tabla, $col);
        if ($tipo && preg_match('/char\((\d+)\)/i', $tipo, $m) && Tools::strlen($texto) > (int) $m[1]) {
            throw new Exception('El campo ' . $que . ' admite ' . (int) $m[1] . ' caracteres como máximo en esta tienda.');
        }
    }

    protected function planLineaNueva(array $l, array &$p)
    {
        $idProduct = (int) $l['id_product'];
        $idAttr = (int) $l['id_attr'];
        $prod = new Product($idProduct, false, (int) $this->order->id_lang, (int) $this->order->id_shop);
        if (!Validate::isLoadedObject($prod)) {
            throw new Exception('El producto ' . $idProduct . ' ya no existe.');
        }
        $nombre = trim((string) $l['nombre']);
        $nombre = $nombre === '' ? (string) $prod->name : $nombre;
        $this->medir('order_detail', 'product_name', $nombre, 'nombre');
        $this->medir('order_detail', 'product_reference', trim((string) $l['ref']), 'referencia');
        $cant = $this->cantidad($l['cant'], $nombre);
        $clave = (string) $l['iva'];
        $calc = $this->calculadora($clave);
        $dto = self::num($l['dto']);
        $eco = 0.0;
        $ecoTasa = 0.0;
        if (Configuration::get('PS_USE_ECOTAX') && (float) $prod->ecotax > 0) {
            $eco = (float) Tools::convertPrice((float) $prod->ecotax, $this->moneda);
            $ecoTasa = (float) Tax::getProductEcotaxRate((int) $this->direccionFiscal()->id);
        }
        $precio = self::precio($l['modo'] === 'final' ? 'final' : 'base', self::num($l['modo'] === 'final' ? $l['final'] : $l['base']), $dto, $calc, $eco, $ecoTasa);
        if ($precio['te'] < 0) {
            throw new Exception('El precio de «' . $nombre . '» no puede ser negativo.');
        }
        $op = $this->opcionesIva();
        $comb = $idAttr ? new Combination($idAttr) : null;
        if ($idAttr && (!Validate::isLoadedObject($comb) || (int) $comb->id_product !== $idProduct)) {
            throw new Exception('La combinación elegida de «' . $nombre . '» ya no existe.');
        }
        $de = function ($campo) use ($comb, $prod) {
            return $comb && !empty($comb->$campo) ? $comb->$campo : (isset($prod->$campo) ? $prod->$campo : '');
        };
        $stock = (int) StockAvailable::getQuantityAvailableByProduct($idProduct, $idAttr, (int) $this->order->id_shop);
        $fila = array(
            'id_order' => (int) $this->order->id,
            'id_order_invoice' => 0,
            'id_warehouse' => 0,
            'id_shop' => (int) $this->order->id_shop,
            'product_id' => $idProduct,
            'product_attribute_id' => $idAttr,
            'product_name' => $nombre,
            'product_quantity' => $cant,
            'product_quantity_in_stock' => max(0, min($cant, $stock)),
            'product_price' => $precio['base'],
            'reduction_percent' => $dto,
            'product_ean13' => (string) $de('ean13'),
            'product_isbn' => (string) $de('isbn'),
            'product_upc' => (string) $de('upc'),
            'product_reference' => trim((string) $l['ref']),
            'product_supplier_reference' => trim((string) $l['ref_prov']),
            'product_weight' => self::num($l['peso']),
            'id_tax_rules_group' => isset($op[$clave]) && $op[$clave]['grupo'] ? $op[$clave]['grupo'] : 0,
            'tax_computation_method' => (int) $calc->computation_method,
            'tax_name' => '',
            'tax_rate' => (float) $calc->getTotalRate(),
            'ecotax' => $precio['te'] > 0 ? $eco : 0.0,
            'ecotax_tax_rate' => $ecoTasa,
            'download_deadline' => '0000-00-00 00:00:00',
            'unit_price_tax_excl' => $precio['te'],
            'unit_price_tax_incl' => $precio['ti'],
            'total_price_tax_excl' => $this->totalLinea($precio['te'], $cant),
            'total_price_tax_incl' => $this->totalLinea($precio['ti'], $cant),
            'purchase_supplier_price' => (float) ($comb && (float) $comb->wholesale_price ? $comb->wholesale_price : $prod->wholesale_price),
            'original_product_price' => (float) Product::getPriceStatic($idProduct, false, $idAttr ? $idAttr : null, 6, null, false, false),
            'original_wholesale_price' => (float) ($comb && (float) $comb->wholesale_price ? $comb->wholesale_price : $prod->wholesale_price),
        );
        if (JosraeditapedidosHistorial::hayColumna('order_detail', 'product_mpn')) {
            $fila['product_mpn'] = (string) $de('mpn');
        }
        if ($idDescarga = (int) ProductDownload::getIdFromIdProduct($idProduct)) {
            $descarga = new ProductDownload($idDescarga);
            $fila['download_deadline'] = $descarga->getDeadLine();
            $fila['download_hash'] = $descarga->getHash();
        }
        $p['lineas_dinero'] = true;
        $p['cambios'][] = 'Añadido: ' . $cant . ' × ' . $nombre . ' a ' . $this->dinero($precio['ti']);
        $p['stock'][] = array($idProduct, $idAttr, -$cant, (int) $this->order->id_shop, $nombre);

        return array('fila' => $fila, 'iva' => $this->idsDeClave($clave));
    }

    /** Líneas, envío, envoltorio y descuentos → totales del pedido */
    protected function planTotales(array $in, array $o, array &$p)
    {
        $n = array(
            'total_products' => (float) $o['total_products'],
            'total_products_wt' => (float) $o['total_products_wt'],
            'total_shipping_tax_excl' => (float) $o['total_shipping_tax_excl'],
            'total_shipping_tax_incl' => (float) $o['total_shipping_tax_incl'],
            'total_wrapping_tax_excl' => (float) $o['total_wrapping_tax_excl'],
            'total_wrapping_tax_incl' => (float) $o['total_wrapping_tax_incl'],
            'total_discounts_tax_excl' => (float) $o['total_discounts_tax_excl'],
            'total_discounts_tax_incl' => (float) $o['total_discounts_tax_incl'],
        );
        $viejo = $n;

        if ($p['lineas_dinero']) {
            foreach (array('total_products' => 'total_price_tax_excl', 'total_products_wt' => 'total_price_tax_incl') as $tot => $col) {
                $s0 = 0;
                $s1 = 0;
                foreach ($this->copia['order_detail'] as $d) {
                    $id = (int) $d['id_order_detail'];
                    $s0 += (float) $d[$col];
                    if (!in_array($id, $p['del'], true)) {
                        $s1 += isset($p['upd'][$id][$col]) ? (float) $p['upd'][$id][$col] : (float) $d[$col];
                    }
                }
                foreach ($p['add'] as $a) {
                    $s1 += (float) $a['fila'][$col];
                }
                // Si el pedido ya venía descuadrado de antes, se respeta su diferencia
                $n[$tot] = abs($s0 - $viejo[$tot]) < 0.02 ? $this->red($s1) : $this->red($viejo[$tot] + $s1 - $s0);
            }
        }

        $this->planEnvio($in, $p, $n);

        if (isset($in['envoltorio']) && !empty($in['envoltorio']['tocado'])) {
            $te = $this->red(self::num($in['envoltorio']['te']));
            $ti = $this->red(self::num($in['envoltorio']['ti']));
            if ($te < 0 || $ti < $te) {
                throw new Exception('Envoltorio: el importe con impuestos no puede ser menor que sin impuestos.');
            }
            if ($this->distinto($te, $n['total_wrapping_tax_excl']) || $this->distinto($ti, $n['total_wrapping_tax_incl'])) {
                $p['cambios'][] = 'Envoltorio: ' . $this->dinero($n['total_wrapping_tax_incl']) . ' → ' . $this->dinero($ti);
                $p['envoltorio'] = array('te' => $te, 'ti' => $ti);
                $n['total_wrapping_tax_excl'] = $te;
                $n['total_wrapping_tax_incl'] = $ti;
            }
        }

        $this->planDescuentos($in, $p, $n);

        $suma = function (array $x, $con) {
            return $con
                ? $x['total_products_wt'] + $x['total_shipping_tax_incl'] + $x['total_wrapping_tax_incl'] - $x['total_discounts_tax_incl']
                : $x['total_products'] + $x['total_shipping_tax_excl'] + $x['total_wrapping_tax_excl'] - $x['total_discounts_tax_excl'];
        };
        $hayCambio = false;
        foreach ($n as $k => $v) {
            $hayCambio = $hayCambio || $this->distinto($v, $viejo[$k]);
        }
        $p['viejo'] = $viejo + array('total' => (float) $o['total_paid_tax_incl'], 'total_te' => (float) $o['total_paid_tax_excl']);
        $p['nuevo'] = $n + array('total' => (float) $o['total_paid_tax_incl'], 'total_te' => (float) $o['total_paid_tax_excl']);
        if (!$hayCambio) {
            return;
        }
        // Algunos módulos de pago suman comisiones al total sin apuntarlas en ningún sitio: se conservan
        $extra = (float) $o['total_paid_tax_incl'] - $suma($viejo, true);
        $extraTe = (float) $o['total_paid_tax_excl'] - $suma($viejo, false);
        $extra = abs($extra) < 0.02 ? 0 : $extra;
        $extraTe = abs($extraTe) < 0.02 ? 0 : $extraTe;
        $total = $this->red($suma($n, true) + $extra);
        $totalTe = $this->red($suma($n, false) + $extraTe);
        if ($total < 0 || $totalTe < 0) {
            throw new Exception('El total quedaría en negativo (' . $this->dinero($total) . '): baja los descuentos.');
        }
        if ($extra) {
            $p['avisos'][] = 'El total de este pedido ya incluía ' . $this->dinero($extra) . ' que no son productos, envío, envoltorio ni descuentos (por ejemplo, la comisión del pago). Se mantiene.';
        }
        $p['nuevo']['total'] = $total;
        $p['nuevo']['total_te'] = $totalTe;
        $p['orders'] = $n + array(
            'total_shipping' => $n['total_shipping_tax_incl'],
            'total_wrapping' => $n['total_wrapping_tax_incl'],
            'total_discounts' => $n['total_discounts_tax_incl'],
            'total_paid' => $total,
            'total_paid_tax_incl' => $total,
            'total_paid_tax_excl' => $totalTe,
        );
    }

    /** Línea de transporte del pedido que se edita (la última, como la ficha nativa) */
    public function filaEnvio()
    {
        $n = count($this->copia['order_carrier']);

        return $n ? $this->copia['order_carrier'][$n - 1] : null;
    }

    protected function planEnvio(array $in, array &$p, array &$n)
    {
        $fila = $this->filaEnvio();
        $e = isset($in['envio']) ? (array) $in['envio'] : array();
        $cambio = array();
        $viejoCarrier = (int) $this->order->id_carrier;

        if ($e) {
            $idCarrier = (int) $e['id_carrier'];
            if ($idCarrier !== $viejoCarrier) {
                $c = new Carrier($idCarrier);
                if ($idCarrier && !Validate::isLoadedObject($c)) {
                    throw new Exception('El transportista elegido ya no existe.');
                }
                $v = new Carrier($viejoCarrier);
                $cambio['id_carrier'] = $idCarrier;
                $p['orders_extra']['id_carrier'] = $idCarrier;
                $p['cambios'][] = 'Transportista: ' . ($viejoCarrier ? $v->name : 'ninguno') . ' → ' . ($idCarrier ? $c->name : 'ninguno');
            }
            if (!empty($e['tocado'])) {
                $calc = $this->calculadora((string) $e['iva']);
                $f = 1 + (float) $calc->getTotalRate() / 100;
                if ($e['modo'] === 'final') {
                    $ti = $this->red(self::num($e['ti']));
                    $te = $this->red($ti / $f);
                } else {
                    $te = $this->red(self::num($e['te']));
                    $ti = $this->red($te * $f);
                }
                if ($te < 0) {
                    throw new Exception('El envío no puede ser negativo.');
                }
                $te0 = $fila ? (float) $fila['shipping_cost_tax_excl'] : $n['total_shipping_tax_excl'];
                $ti0 = $fila ? (float) $fila['shipping_cost_tax_incl'] : $n['total_shipping_tax_incl'];
                $tasa = (float) $calc->getTotalRate();
                if ($this->distinto($te, $te0) || $this->distinto($ti, $ti0) || $this->distinto($tasa, $this->order->carrier_tax_rate)) {
                    $p['cambios'][] = 'Envío: ' . $this->dinero($ti0) . ' → ' . $this->dinero($ti) . ' con impuestos';
                    $cambio['shipping_cost_tax_excl'] = $te;
                    $cambio['shipping_cost_tax_incl'] = $ti;
                    $p['orders_extra']['carrier_tax_rate'] = $tasa;
                    $p['envio_iva'] = $calc;
                    // Con varios envíos en el pedido, los demás se respetan
                    $n['total_shipping_tax_excl'] = $this->red($n['total_shipping_tax_excl'] + $te - $te0);
                    $n['total_shipping_tax_incl'] = $this->red($n['total_shipping_tax_incl'] + $ti - $ti0);
                }
            }
            $seg = trim((string) $e['seguimiento']);
            if (!$this->igual($seg, $fila ? $fila['tracking_number'] : '')) {
                if ($seg !== '' && !Validate::isTrackingNumber($seg)) {
                    throw new Exception('El número de seguimiento tiene caracteres que PrestaShop no admite.');
                }
                $this->medir('order_carrier', 'tracking_number', $seg, 'número de seguimiento');
                $cambio['tracking_number'] = $seg;
                $p['cambios'][] = 'Seguimiento: «' . ($fila ? $fila['tracking_number'] : '') . '» → «' . $seg . '»';
            }
            if (!empty($e['fecha']) && $fila) {
                $fecha = self::fecha($e['fecha'], 'La fecha del envío');
                if (Tools::substr($fecha, 0, 16) !== Tools::substr($fila['date_add'], 0, 16)) {
                    $cambio['date_add'] = $fecha;
                    $p['cambios'][] = 'Fecha del envío: ' . date('d/m/Y H:i', strtotime($fecha));
                }
            }
        }

        // Peso: el que se escriba o, si no se toca, la suma de peso × cantidad cuando cambian las líneas
        $pesoFila = $fila ? (float) $fila['weight'] : 0;
        if ($e && !empty($e['peso_tocado'])) {
            $peso = self::num($e['peso']);
            if ($peso < 0) {
                throw new Exception('El peso del envío no puede ser negativo.');
            }
        } else {
            $peso = $pesoFila;
            $delta = 0;
            foreach ($this->copia['order_detail'] as $d) {
                $id = (int) $d['id_order_detail'];
                $a = (float) $d['product_weight'] * (int) $d['product_quantity'];
                $u = isset($p['upd'][$id]) ? $p['upd'][$id] : array();
                $b = in_array($id, $p['del'], true) ? 0
                    : (float) (isset($u['product_weight']) ? $u['product_weight'] : $d['product_weight']) * (int) (isset($u['product_quantity']) ? $u['product_quantity'] : $d['product_quantity']);
                $delta += $b - $a;
            }
            foreach ($p['add'] as $a) {
                $delta += (float) $a['fila']['product_weight'] * (int) $a['fila']['product_quantity'];
            }
            $peso = max(0, round($pesoFila + $delta, 6));
        }
        if ($this->distinto($peso, $pesoFila)) {
            $cambio['weight'] = (float) $peso;
            $p['cambios'][] = 'Peso del envío: ' . $pesoFila . ' → ' . (float) $peso . ' kg';
        }
        $p['envio'] = $cambio ? $cambio : null;
    }

    protected function planDescuentos(array $in, array &$p, array &$n)
    {
        $filas = array();
        foreach ($this->copia['order_cart_rule'] as $r) {
            if (empty($r['deleted'])) {
                $filas[(int) $r['id_order_cart_rule']] = $r;
            }
        }
        $dti = 0;
        $dte = 0;
        $ratio = $n['total_products_wt'] > 0 ? $n['total_products'] / $n['total_products_wt'] : 1;
        foreach (isset($in['dto_borrados']) ? (array) $in['dto_borrados'] : array() as $id) {
            if (isset($filas[(int) $id])) {
                $r = $filas[(int) $id];
                $p['dto_del'][(int) $id] = (int) $r['id_cart_rule'];
                $p['cambios'][] = 'Quitado el descuento «' . $r['name'] . '» de ' . $this->dinero($r['value']);
                $dti -= (float) $r['value'];
                $dte -= (float) $r['value_tax_excl'];
            }
        }
        foreach (isset($in['descuentos']) ? (array) $in['descuentos'] : array() as $x) {
            $id = (int) $x['id'];
            $nombre = trim((string) $x['nombre']);
            if ($nombre === '') {
                throw new Exception('Hay un descuento sin nombre.');
            }
            $valor = self::num($x['valor']);
            if ($valor < 0) {
                throw new Exception('El descuento «' . $nombre . '» tiene que ir en positivo.');
            }
            if (!$id) {
                $ti = $x['tipo'] === 'p' ? $this->red($n['total_products_wt'] * $valor / 100) : $this->red($valor);
                if (!$ti) {
                    continue;
                }
                $te = $this->red($ti * $ratio);
                $p['dto_add'][] = array('nombre' => $nombre, 'ti' => $ti, 'te' => $te);
                $p['cambios'][] = 'Nuevo descuento «' . $nombre . '» de ' . $this->dinero($ti);
                $dti += $ti;
                $dte += $te;
                continue;
            }
            if (!isset($filas[$id]) || isset($p['dto_del'][$id])) {
                continue;
            }
            $r = $filas[$id];
            $f = array();
            if (!$this->igual($nombre, $r['name'])) {
                $f['name'] = $nombre;
                $p['cambios'][] = 'Descuento «' . $r['name'] . '» renombrado a «' . $nombre . '»';
            }
            $ti = $this->red($valor);
            if ($this->distinto($ti, $this->red((float) $r['value']))) {
                $te = $this->red($ti * ((float) $r['value'] > 0 ? (float) $r['value_tax_excl'] / (float) $r['value'] : $ratio));
                $f['value'] = $ti;
                $f['value_tax_excl'] = $te;
                $p['cambios'][] = 'Descuento «' . $nombre . '»: ' . $this->dinero($r['value']) . ' → ' . $this->dinero($ti);
                $dti += $ti - (float) $r['value'];
                $dte += $te - (float) $r['value_tax_excl'];
            }
            if ($f) {
                $p['dto_upd'][$id] = $f;
            }
        }
        if ($this->distinto($dti, 0) || $this->distinto($dte, 0)) {
            $n['total_discounts_tax_incl'] = max(0, $this->red($n['total_discounts_tax_incl'] + $dti));
            $n['total_discounts_tax_excl'] = max(0, $this->red($n['total_discounts_tax_excl'] + $dte));
        }
    }

    protected function planPagos(array $in, array $o, array &$p)
    {
        $filas = array();
        $suma = 0;
        foreach ($this->copia['order_payment'] as $f) {
            $filas[(int) $f['id_order_payment']] = $f;
            $suma += $this->enMonedaPedido((float) $f['amount'], $f);
        }
        $p['pagado_antes'] = $suma;
        $delta = 0;
        foreach (isset($in['pagos_borrados']) ? (array) $in['pagos_borrados'] : array() as $id) {
            if (isset($filas[(int) $id])) {
                $f = $filas[(int) $id];
                $p['pago_del'][] = (int) $id;
                $p['cambios'][] = 'Quitado el pago de ' . $this->dinero($f['amount']) . ' (' . $f['payment_method'] . ')';
                $delta -= $this->enMonedaPedido((float) $f['amount'], $f);
            }
        }
        foreach (isset($in['pagos']) ? (array) $in['pagos'] : array() as $x) {
            $id = (int) $x['id'];
            $imp = round(self::num($x['importe']), 2);
            $metodo = trim((string) $x['metodo']);
            $trans = trim((string) $x['trans']);
            $fecha = self::fecha($x['fecha'], 'La fecha del pago');
            if (!$id) {
                if (!$imp) {
                    continue;
                }
                if ($metodo === '') {
                    throw new Exception('Indica la forma de pago del pago nuevo.');
                }
                $p['pago_add'][] = array('amount' => $imp, 'payment_method' => $metodo, 'transaction_id' => $trans, 'date_add' => $fecha);
                $p['cambios'][] = 'Nuevo pago de ' . $this->dinero($imp) . ' (' . $metodo . ')';
                $delta += $imp;
                continue;
            }
            if (!isset($filas[$id]) || in_array($id, $p['pago_del'], true)) {
                continue;
            }
            $f = $filas[$id];
            $c = array();
            if ($this->distinto($imp, round((float) $f['amount'], 2))) {
                $c['amount'] = $imp;
                $p['cambios'][] = 'Pago (' . $f['payment_method'] . '): ' . $this->dinero($f['amount']) . ' → ' . $this->dinero($imp);
                $delta += $this->enMonedaPedido($imp - (float) $f['amount'], $f);
            }
            if (!$this->igual($metodo, $f['payment_method'])) {
                $c['payment_method'] = $metodo;
                $p['cambios'][] = 'Forma de pago del pago: «' . $f['payment_method'] . '» → «' . $metodo . '»';
            }
            if (!$this->igual($trans, $f['transaction_id'])) {
                $c['transaction_id'] = $trans;
                $p['cambios'][] = 'Transacción del pago: «' . $f['transaction_id'] . '» → «' . $trans . '»';
            }
            if (Tools::substr($fecha, 0, 16) !== Tools::substr($f['date_add'], 0, 16)) {
                $c['date_add'] = $fecha;
                $p['cambios'][] = 'Fecha del pago: ' . date('d/m/Y H:i', strtotime($fecha));
            }
            if ($c) {
                $p['pago_upd'][$id] = $c;
            }
        }
        $p['pagado'] = $this->red($suma + $delta);
        if ($this->distinto($delta, 0)) {
            $p['orders_extra']['total_paid_real'] = $this->red((float) $o['total_paid_real'] + $delta);
        }
    }

    protected function enMonedaPedido($importe, array $pago)
    {
        if ((int) $pago['id_currency'] === (int) $this->order->id_currency || !(float) $pago['conversion_rate']) {
            return $importe;
        }

        return $this->red($importe / (float) $pago['conversion_rate'] * (float) $this->order->conversion_rate);
    }

    /** Fecha de un campo datetime-local → Y-m-d H:i:s */
    public static function fecha($v, $que)
    {
        $t = strtotime(str_replace('T', ' ', (string) $v));
        if (!$t || $t < 0) {
            throw new Exception($que . ' no es válida.');
        }

        return date('Y-m-d H:i:s', $t);
    }

    protected function planDatos(array $in, array $o, array &$p)
    {
        $d = isset($in['datos']) ? (array) $in['datos'] : array();
        if (!$d) {
            return;
        }
        if (!empty($d['fecha'])) {
            $fecha = self::fecha($d['fecha'], 'La fecha del pedido');
            if (Tools::substr($fecha, 0, 16) !== Tools::substr($o['date_add'], 0, 16)) {
                $p['orders_extra']['date_add'] = $fecha;
                $p['cambios'][] = 'Fecha del pedido: ' . date('d/m/Y H:i', strtotime($o['date_add'])) . ' → ' . date('d/m/Y H:i', strtotime($fecha));
            }
        }
        $ref = trim((string) $d['referencia']);
        if (!$this->igual($ref, $o['reference'])) {
            if ($ref === '' || !preg_match('/^[\p{L}0-9 _.\/#-]+$/u', $ref)) {
                throw new Exception('La referencia solo admite letras, números, espacios y los signos _ . / # -');
            }
            $this->medir('orders', 'reference', $ref, 'referencia');
            $this->medir('order_payment', 'order_reference', $ref, 'referencia');
            // Los pagos se enlazan por la referencia: no puede coincidir con la de otro pedido ni separar pedidos que la comparten
            $otros = JosraeditapedidosHistorial::filas('SELECT id_order, reference FROM `' . _DB_PREFIX_ . 'orders` WHERE id_order <> ' . (int) $o['id_order'] . ' AND reference IN (' . JosraeditapedidosHistorial::valor($ref) . ', ' . JosraeditapedidosHistorial::valor((string) $o['reference']) . ')');
            if ($otros) {
                throw new Exception($otros[0]['reference'] === $ref
                    ? 'La referencia ' . $ref . ' ya la usa el pedido ' . (int) $otros[0]['id_order'] . ' y se mezclarían los pagos.'
                    : 'Este pedido comparte la referencia y los pagos con el pedido ' . (int) $otros[0]['id_order'] . ' (salieron de la misma compra): no se puede cambiar solo aquí.');
            }
            $p['orders_extra']['reference'] = $ref;
            $p['cambios'][] = 'Referencia: ' . $o['reference'] . ' → ' . $ref;
        }
        foreach (array('payment' => 'forma_pago', 'module' => 'modulo_pago') as $col => $campo) {
            $v = trim((string) $d[$campo]);
            if (!$this->igual($v, $o[$col])) {
                if ($v === '') {
                    throw new Exception('La forma de pago del pedido no puede quedar vacía.');
                }
                $p['orders_extra'][$col] = $v;
                $p['cambios'][] = ($col === 'payment' ? 'Forma de pago: ' : 'Módulo de pago: ') . $o[$col] . ' → ' . $v;
            }
        }

        $idCliente = (int) $d['id_cliente'];
        if ($idCliente !== (int) $o['id_customer']) {
            $c = new Customer($idCliente);
            if (!Validate::isLoadedObject($c)) {
                throw new Exception('El cliente ' . $idCliente . ' no existe.');
            }
            $v = new Customer((int) $o['id_customer']);
            $p['cliente'] = array('id_customer' => $idCliente, 'secure_key' => $c->secure_key);
            $p['cambios'][] = 'Cliente: ' . $v->firstname . ' ' . $v->lastname . ' → ' . $c->firstname . ' ' . $c->lastname . ' (' . $idCliente . ')';
            $p['avisos'][] = 'Al cambiar de cliente no se recalculan los precios ni los impuestos: revísalos si el nuevo tiene otro grupo, país o recargo.';
        }
        foreach (array('envio' => array('id_address_delivery', 'Dirección de envío'), 'factura' => array('id_address_invoice', 'Dirección de facturación')) as $k => $x) {
            $dir = (array) $d['dir_' . $k];
            $id = (int) $dir['id'];
            $a = new Address($id);
            if (!Validate::isLoadedObject($a) || ((int) $a->id_customer !== $idCliente && $id !== (int) $o[$x[0]])) {
                throw new Exception($x[1] . ': elige una dirección del cliente.');
            }
            if ((int) $a->id_customer !== $idCliente && $p['cliente']) {
                throw new Exception($x[1] . ': la dirección actual es del cliente anterior. Elige una del cliente nuevo.');
            }
            if (!empty($dir['editada'])) {
                $p['dir'][$x[0]] = $this->direccionNueva($a, (array) $dir['campos'], !empty($dir['guardar']), $x[1], $idCliente);
                $p['cambios'][] = $x[1] . ' modificada' . (!empty($dir['guardar']) ? ' (también en la libreta del cliente)' : ' solo en este pedido');
            } elseif ($id !== (int) $o[$x[0]]) {
                $p['orders_extra'][$x[0]] = $id;
                $p['cambios'][] = $x[1] . ': ' . $a->alias . ' (' . $a->address1 . ', ' . $a->city . ')';
            }
        }
        if (isset($d['nota'])) {
            $nota = trim(str_replace("\r\n", "\n", (string) $d['nota']));
            if ($nota !== trim(str_replace("\r\n", "\n", $this->nota()))) {
                $p['nota'] = $nota;
                $p['cambios'][] = 'Nota interna modificada';
            }
        }
    }

    public function nota()
    {
        if (JosraeditapedidosHistorial::hayColumna('orders', 'note')) {
            return (string) $this->copia['orders'][0]['note'];
        }

        return $this->copia['josraeditapedidos_nota'] ? (string) $this->copia['josraeditapedidos_nota'][0]['nota'] : '';
    }

    public static function camposDireccion()
    {
        return array('company', 'firstname', 'lastname', 'vat_number', 'dni', 'address1', 'address2', 'postcode', 'city', 'id_country', 'id_state', 'phone', 'phone_mobile', 'other');
    }

    /**
     * La dirección editada se guarda como nueva: así no cambia en los demás pedidos que la usan.
     * Si no se pide guardarla en la libreta, el cliente no la ve en su cuenta.
     */
    protected function direccionNueva(Address $base, array $campos, $libreta, $que, $idCliente)
    {
        $a = new Address();
        foreach (array('alias', 'id_manufacturer', 'id_supplier', 'id_warehouse') as $c) {
            $a->$c = $base->$c;
        }
        $a->id_customer = (int) $idCliente;
        foreach (self::camposDireccion() as $c) {
            $a->$c = isset($campos[$c]) ? trim((string) $campos[$c]) : $base->$c;
        }
        $a->id_country = (int) $a->id_country;
        $a->id_state = (int) $a->id_state;
        $pais = new Country((int) $a->id_country);
        if (!Validate::isLoadedObject($pais)) {
            throw new Exception($que . ': elige un país.');
        }
        if (!$pais->contains_states) {
            $a->id_state = 0;
        } elseif (!$a->id_state) {
            throw new Exception($que . ': elige una provincia.');
        }
        $a->country = $pais->name[(int) $this->ctx->language->id];
        $a->deleted = $libreta ? 0 : 1;
        $r = $a->validateFields(false, true);
        if ($r !== true) {
            throw new Exception($que . ': ' . strip_tags((string) $r));
        }

        return $a;
    }

    /* ------------------------------ Guardar ------------------------------ */

    /** Guarda el plan. Devuelve los avisos posteriores (stock, otros módulos). */
    public function guardar(array $in)
    {
        $plan = $this->plan($in);
        if (!$plan['cambios']) {
            throw new Exception('No hay ningún cambio que guardar.');
        }
        $yo = $this;

        return JosraeditapedidosHistorial::ejecutar((int) $this->order->id, 'edicion', function () use ($yo, $plan) {
            $yo->aplicar($plan);

            return array('resumen' => $plan['cambios'], 'stock' => $plan['stock']);
        });
    }

    protected function facturaPrincipal()
    {
        $id = 0;
        foreach ($this->copia['order_invoice'] as $f) {
            if ((int) $f['number'] || !$id) {
                $id = (int) $f['id_order_invoice'];
                if ((int) $f['number']) {
                    break;
                }
            }
        }

        return $id;
    }

    public function aplicar(array $p)
    {
        $idOrder = (int) $this->order->id;
        $wOrder = 'id_order = ' . $idOrder;
        $idCart = (int) $this->order->id_cart;
        $orden = $p['orders'] + (isset($p['orders_extra']) ? $p['orders_extra'] : array());
        $hoy = date('Y-m-d H:i:s');

        // Cliente y direcciones
        $carrito = array();
        if ($p['cliente']) {
            $orden += $p['cliente'];
            $carrito += $p['cliente'];
        }
        foreach ($p['dir'] as $col => $a) {
            if (!$a->add()) {
                throw new Exception('No se ha podido guardar la dirección.');
            }
            $orden[$col] = (int) $a->id;
        }
        foreach (array('id_address_delivery', 'id_address_invoice') as $col) {
            if (isset($orden[$col])) {
                $carrito[$col] = (int) $orden[$col];
            }
        }

        if ($p['nota'] !== null) {
            if (JosraeditapedidosHistorial::hayColumna('orders', 'note')) {
                $orden['note'] = $p['nota'];
            } else {
                JosraeditapedidosHistorial::sql('REPLACE INTO `' . _DB_PREFIX_ . 'josraeditapedidos_nota` (id_order, nota) VALUES (' . $idOrder . ', ' . JosraeditapedidosHistorial::valor($p['nota']) . ')');
            }
        }

        $orden['date_upd'] = $hoy;
        JosraeditapedidosHistorial::actualizar('orders', $orden, $wOrder);
        if (isset($orden['reference'])) {
            JosraeditapedidosHistorial::actualizar('order_payment', array('order_reference' => $orden['reference']), 'order_reference = ' . JosraeditapedidosHistorial::valor((string) $this->order->reference));
        }
        if ($carrito && $idCart) {
            JosraeditapedidosHistorial::actualizar('cart', $carrito, 'id_cart = ' . $idCart);
        }
        if (isset($carrito['id_address_delivery']) && $idCart) {
            JosraeditapedidosHistorial::sql('UPDATE IGNORE `' . _DB_PREFIX_ . 'cart_product` SET id_address_delivery = ' . (int) $carrito['id_address_delivery'] . ' WHERE id_cart = ' . $idCart);
        }

        $this->aplicarLineas($p, $idCart, $hoy);
        $this->aplicarDescuentos($p, $idCart);

        if ($p['envio'] !== null) {
            $fila = $this->filaEnvio();
            if ($fila) {
                JosraeditapedidosHistorial::actualizar('order_carrier', $p['envio'], 'id_order_carrier = ' . (int) $fila['id_order_carrier']);
            } else {
                JosraeditapedidosHistorial::insertar('order_carrier', $p['envio'] + array(
                    'id_order' => $idOrder,
                    'id_carrier' => (int) $this->order->id_carrier,
                    'id_order_invoice' => $this->facturaPrincipal(),
                    'weight' => 0.0,
                    'shipping_cost_tax_excl' => (float) $this->order->total_shipping_tax_excl,
                    'shipping_cost_tax_incl' => (float) $this->order->total_shipping_tax_incl,
                    'tracking_number' => '',
                    'date_add' => $hoy,
                ));
            }
        }

        $this->aplicarPagos($p, isset($orden['reference']) ? $orden['reference'] : (string) $this->order->reference);

        if ($p['orders'] || $p['iva'] || isset($p['envio_iva'])) {
            // El reparto de impuestos por línea lo recalcula PrestaShop con sus propias fórmulas
            JosraeditapedidosHistorial::limpiarCache($idOrder);
            $order = new Order($idOrder);
            $order->updateOrderDetailTax();
            $this->aplicarFacturas($p);
        }
    }

    protected function aplicarLineas(array $p, $idCart, $hoy)
    {
        $porId = array();
        foreach ($this->copia['order_detail'] as $d) {
            $porId[(int) $d['id_order_detail']] = $d;
        }
        foreach ($p['del'] as $id) {
            JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'order_detail_tax` WHERE id_order_detail = ' . (int) $id);
            JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'order_detail` WHERE id_order_detail = ' . (int) $id);
            $d = $porId[$id];
            $this->carrito($idCart, (int) $d['product_id'], (int) $d['product_attribute_id'], (int) $d['id_customization'], -(int) $d['product_quantity'], $hoy);
        }
        foreach ($p['upd'] as $id => $f) {
            JosraeditapedidosHistorial::actualizar('order_detail', $f, 'id_order_detail = ' . (int) $id);
            if (isset($f['product_quantity'])) {
                $d = $porId[$id];
                $this->carrito($idCart, (int) $d['product_id'], (int) $d['product_attribute_id'], (int) $d['id_customization'], (int) $f['product_quantity'] - (int) $d['product_quantity'], $hoy);
            }
        }
        foreach ($p['iva'] as $id => $ids) {
            $this->ponerIva($id, $ids);
        }
        foreach ($p['add'] as $a) {
            $a['fila']['id_order_invoice'] = $this->facturaPrincipal();
            $id = JosraeditapedidosHistorial::insertar('order_detail', $a['fila']);
            $this->ponerIva($id, $a['iva']);
            $this->carrito($idCart, (int) $a['fila']['product_id'], (int) $a['fila']['product_attribute_id'], 0, (int) $a['fila']['product_quantity'], $hoy);
        }
    }

    protected function ponerIva($idDetail, array $ids)
    {
        JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'order_detail_tax` WHERE id_order_detail = ' . (int) $idDetail);
        foreach ($ids as $idTax) {
            // Los importes los pone después updateOrderDetailTax()
            JosraeditapedidosHistorial::insertar('order_detail_tax', array('id_order_detail' => (int) $idDetail, 'id_tax' => (int) $idTax, 'unit_amount' => 0.0, 'total_amount' => 0.0));
        }
    }

    /** El carrito del pedido se mantiene igual que sus líneas, porque PrestaShop recalcula desde él */
    protected function carrito($idCart, $idProduct, $idAttr, $idCustom, $delta, $hoy)
    {
        if (!$idCart || !$idProduct || !$delta) {
            return;
        }
        $w = 'id_cart = ' . (int) $idCart . ' AND id_product = ' . (int) $idProduct . ' AND id_product_attribute = ' . (int) $idAttr . ' AND id_customization = ' . (int) $idCustom;
        $r = JosraeditapedidosHistorial::filas('SELECT id_address_delivery, quantity FROM `' . _DB_PREFIX_ . 'cart_product` WHERE ' . $w . ' LIMIT 1');
        if (!$r) {
            if ($delta > 0) {
                $c = JosraeditapedidosHistorial::filas('SELECT id_address_delivery FROM `' . _DB_PREFIX_ . 'cart` WHERE id_cart = ' . (int) $idCart);
                JosraeditapedidosHistorial::insertar('cart_product', array(
                    'id_cart' => (int) $idCart, 'id_product' => (int) $idProduct,
                    'id_address_delivery' => $c ? (int) $c[0]['id_address_delivery'] : 0,
                    'id_shop' => (int) $this->order->id_shop, 'id_product_attribute' => (int) $idAttr,
                    'id_customization' => (int) $idCustom, 'quantity' => (int) $delta, 'date_add' => $hoy,
                ));
            }

            return;
        }
        $w .= ' AND id_address_delivery = ' . (int) $r[0]['id_address_delivery'];
        $q = (int) $r[0]['quantity'] + (int) $delta;
        if ($q > 0) {
            JosraeditapedidosHistorial::actualizar('cart_product', array('quantity' => $q), $w);
        } else {
            JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'cart_product` WHERE ' . $w);
        }
    }

    protected function aplicarDescuentos(array $p, $idCart)
    {
        foreach ($p['dto_del'] as $id => $idRule) {
            JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'order_cart_rule` WHERE id_order_cart_rule = ' . (int) $id);
            JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'cart_cart_rule` WHERE id_cart = ' . (int) $idCart . ' AND id_cart_rule = ' . (int) $idRule);
        }
        foreach ($p['dto_upd'] as $id => $f) {
            JosraeditapedidosHistorial::actualizar('order_cart_rule', $f, 'id_order_cart_rule = ' . (int) $id);
        }
        foreach ($p['dto_add'] as $x) {
            // Igual que la ficha nativa: una regla de un solo uso, inactiva, para este cliente
            $r = new CartRule();
            $r->name = array();
            foreach (Language::getLanguages(false) as $lang) {
                $r->name[(int) $lang['id_lang']] = $x['nombre'];
            }
            $r->date_from = date('Y-m-d H:i:s', strtotime('-1 hour', strtotime($this->order->date_add)));
            $r->date_to = date('Y-m-d H:i:s', strtotime('+1 hour'));
            $r->id_customer = (int) ($p['cliente'] ? $p['cliente']['id_customer'] : $this->order->id_customer);
            $r->quantity = 1;
            $r->quantity_per_user = 1;
            $r->reduction_currency = (int) $this->order->id_currency;
            $r->reduction_amount = $x['ti'];
            $r->reduction_tax = true;
            $r->highlight = false;
            $r->active = false;
            if (!$r->add()) {
                throw new Exception('No se ha podido crear el descuento «' . $x['nombre'] . '».');
            }
            JosraeditapedidosHistorial::insertar('order_cart_rule', array(
                'id_order' => (int) $this->order->id, 'id_cart_rule' => (int) $r->id,
                'id_order_invoice' => $this->facturaPrincipal(), 'name' => $x['nombre'],
                'value' => $x['ti'], 'value_tax_excl' => $x['te'], 'free_shipping' => 0,
            ));
            if ($idCart) {
                JosraeditapedidosHistorial::sql('INSERT IGNORE INTO `' . _DB_PREFIX_ . 'cart_cart_rule` (id_cart, id_cart_rule) VALUES (' . (int) $idCart . ', ' . (int) $r->id . ')');
            }
        }
    }

    protected function aplicarPagos(array $p, $referencia)
    {
        foreach ($p['pago_del'] as $id) {
            JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'order_invoice_payment` WHERE id_order_payment = ' . (int) $id);
            JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'order_payment` WHERE id_order_payment = ' . (int) $id);
        }
        foreach ($p['pago_upd'] as $id => $f) {
            JosraeditapedidosHistorial::actualizar('order_payment', $f, 'id_order_payment = ' . (int) $id);
        }
        foreach ($p['pago_add'] as $f) {
            $f += array(
                'order_reference' => $referencia,
                'id_currency' => (int) $this->order->id_currency,
                'conversion_rate' => (float) $this->order->conversion_rate,
            );
            if (JosraeditapedidosHistorial::hayColumna('order_payment', 'id_employee')) {
                $f['id_employee'] = JosraeditapedidosHistorial::empleado();
            }
            $id = JosraeditapedidosHistorial::insertar('order_payment', $f);
            if ($this->facturas()) {
                JosraeditapedidosHistorial::insertar('order_invoice_payment', array('id_order_invoice' => $this->facturaPrincipal(), 'id_order_payment' => $id, 'id_order' => (int) $this->order->id));
            }
        }
    }

    /** Lleva a las facturas (y albaranes) del pedido los mismos cambios de importe */
    protected function aplicarFacturas(array $p)
    {
        $facturas = $this->copia['order_invoice'];
        if (!$facturas) {
            return;
        }
        $n = $p['nuevo'];
        $v = $p['viejo'];
        $principal = $this->facturaPrincipal();
        $varias = count($facturas) > 1;
        foreach ($facturas as $f) {
            $id = (int) $f['id_order_invoice'];
            if (!$varias) {
                $c = array(
                    'total_products' => $n['total_products'], 'total_products_wt' => $n['total_products_wt'],
                    'total_shipping_tax_excl' => $n['total_shipping_tax_excl'], 'total_shipping_tax_incl' => $n['total_shipping_tax_incl'],
                    'total_wrapping_tax_excl' => $n['total_wrapping_tax_excl'], 'total_wrapping_tax_incl' => $n['total_wrapping_tax_incl'],
                    'total_discount_tax_excl' => $n['total_discounts_tax_excl'], 'total_discount_tax_incl' => $n['total_discounts_tax_incl'],
                    'total_paid_tax_excl' => $n['total_te'], 'total_paid_tax_incl' => $n['total'],
                );
            } else {
                // Con varias facturas, cada una recoge el cambio de sus líneas; envío, envoltorio y descuentos van a la principal
                $d = array('total_products' => 0, 'total_products_wt' => 0);
                foreach ($this->copia['order_detail'] as $l) {
                    if ((int) $l['id_order_invoice'] !== $id) {
                        continue;
                    }
                    $idl = (int) $l['id_order_detail'];
                    foreach (array('total_products' => 'total_price_tax_excl', 'total_products_wt' => 'total_price_tax_incl') as $t => $col) {
                        $nuevo = in_array($idl, $p['del'], true) ? 0 : (isset($p['upd'][$idl][$col]) ? $p['upd'][$idl][$col] : (float) $l[$col]);
                        $d[$t] += $nuevo - (float) $l[$col];
                    }
                }
                $d += array('total_shipping_tax_excl' => 0, 'total_shipping_tax_incl' => 0, 'total_wrapping_tax_excl' => 0, 'total_wrapping_tax_incl' => 0, 'total_discount_tax_excl' => 0, 'total_discount_tax_incl' => 0);
                if ($id === $principal) {
                    foreach ($p['add'] as $a) {
                        $d['total_products'] += $a['fila']['total_price_tax_excl'];
                        $d['total_products_wt'] += $a['fila']['total_price_tax_incl'];
                    }
                    foreach (array('shipping' => 'shipping', 'wrapping' => 'wrapping', 'discount' => 'discounts') as $a => $b) {
                        foreach (array('excl', 'incl') as $x) {
                            $d['total_' . $a . '_tax_' . $x] = $n['total_' . $b . '_tax_' . $x] - $v['total_' . $b . '_tax_' . $x];
                        }
                    }
                }
                $c = array();
                foreach ($d as $k => $delta) {
                    $c[$k] = $this->red((float) $f[$k] + $delta);
                }
                $c['total_paid_tax_excl'] = $this->red((float) $f['total_paid_tax_excl'] + $d['total_products'] + $d['total_shipping_tax_excl'] + $d['total_wrapping_tax_excl'] - $d['total_discount_tax_excl']);
                $c['total_paid_tax_incl'] = $this->red((float) $f['total_paid_tax_incl'] + $d['total_products_wt'] + $d['total_shipping_tax_incl'] + $d['total_wrapping_tax_incl'] - $d['total_discount_tax_incl']);
            }
            JosraeditapedidosHistorial::actualizar('order_invoice', array_map('floatval', $c), 'id_order_invoice = ' . $id);
            if ($id !== $principal) {
                continue;
            }
            if (isset($p['envio_iva'])) {
                $this->impuestosFactura($id, 'shipping', $p['envio_iva'], (float) $c['total_shipping_tax_excl'], (float) $c['total_shipping_tax_incl']);
            }
            if ($p['envoltorio']) {
                $calc = TaxManagerFactory::getManager($this->direccionFiscal(), (int) Configuration::get('PS_GIFT_WRAPPING_TAX_RULES_GROUP'))->getTaxCalculator();
                $this->impuestosFactura($id, 'wrapping', $calc, (float) $c['total_wrapping_tax_excl'], (float) $c['total_wrapping_tax_incl']);
            }
        }
    }

    /** Desglose de impuestos del envío o el envoltorio: IVA y recargo por separado, sumando justo la diferencia */
    protected function impuestosFactura($idInvoice, $tipo, $calc, $te, $ti)
    {
        JosraeditapedidosHistorial::sql('DELETE FROM `' . _DB_PREFIX_ . 'order_invoice_tax` WHERE id_order_invoice = ' . (int) $idInvoice . ' AND `type` = \'' . pSQL($tipo) . '\'');
        $importes = $calc->getTaxesAmount($te);
        $total = $this->red($ti - $te);
        $suma = 0;
        $i = 0;
        foreach ($importes as $idTax => $imp) {
            ++$i;
            $imp = $i === count($importes) ? $this->red($total - $suma) : $this->red($imp);
            $suma += $imp;
            if ((int) $idTax) {
                JosraeditapedidosHistorial::insertar('order_invoice_tax', array('id_order_invoice' => (int) $idInvoice, 'type' => $tipo, 'id_tax' => (int) $idTax, 'amount' => (float) $imp));
            }
        }
    }
}

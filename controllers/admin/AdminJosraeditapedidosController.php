<?php
/**
 * Pantalla propia del módulo: listado de pedidos y editor.
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class AdminJosraeditapedidosController extends ModuleAdminController
{
    public function __construct()
    {
        $this->bootstrap = true;
        $this->table = 'order';
        $this->className = 'Order';
        $this->identifier = 'id_order';
        $this->lang = false;
        $this->explicitSelect = true;
        $this->allow_export = false;
        $this->list_no_link = false;

        parent::__construct();

        $p = _DB_PREFIX_;
        $idLang = (int) $this->context->language->id;
        $empresa = 'COALESCE(NULLIF(ad.`company`, \'\'), NULLIF(c.`company`, \'\'))';
        $this->_select = 'a.id_currency, os.`color`, osl.`name` AS `osname`,
            CONCAT(c.`firstname`, \' \', c.`lastname`, IF(' . $empresa . ' IS NULL, \'\', CONCAT(\' (\', ' . $empresa . ', \')\'))) AS `cliente`';
        $this->_join = 'LEFT JOIN `' . $p . 'customer` c ON c.`id_customer` = a.`id_customer`
            LEFT JOIN `' . $p . 'address` ad ON ad.`id_address` = a.`id_address_invoice`
            LEFT JOIN `' . $p . 'order_state` os ON os.`id_order_state` = a.`current_state`
            LEFT JOIN `' . $p . 'order_state_lang` osl ON osl.`id_order_state` = os.`id_order_state` AND osl.`id_lang` = ' . $idLang;
        $this->_orderBy = 'id_order';
        $this->_orderWay = 'DESC';
        $this->_use_found_rows = true;
        $this->shopLinkType = 'shop';
        $this->shopShareDatas = Shop::SHARE_ORDER;
        $this->addRowAction('edit');

        $estados = array();
        foreach (OrderState::getOrderStates($idLang) as $e) {
            $estados[(int) $e['id_order_state']] = $e['name'];
        }
        $this->fields_list = array(
            'id_order' => array('title' => 'ID', 'align' => 'text-center', 'class' => 'fixed-width-xs', 'filter_key' => 'a!id_order'),
            'reference' => array('title' => 'Referencia', 'filter_key' => 'a!reference'),
            'cliente' => array('title' => 'Cliente', 'havingFilter' => true),
            'total_paid_tax_incl' => array('title' => 'Total', 'align' => 'text-right', 'callback' => 'pintarTotal', 'filter_key' => 'a!total_paid_tax_incl'),
            'payment' => array('title' => 'Pago', 'filter_key' => 'a!payment'),
            'osname' => array('title' => 'Estado', 'type' => 'select', 'color' => 'color', 'list' => $estados, 'filter_key' => 'os!id_order_state', 'filter_type' => 'int', 'order_key' => 'osname'),
            'invoice_number' => array('title' => 'Factura', 'align' => 'text-center', 'callback' => 'pintarFactura', 'filter_key' => 'a!invoice_number'),
            'date_add' => array('title' => 'Fecha', 'align' => 'text-right', 'type' => 'datetime', 'filter_key' => 'a!date_add'),
        );
    }

    public function pintarTotal($valor, $fila)
    {
        static $monedas = array();
        $id = (int) $fila['id_currency'];
        if (!isset($monedas[$id])) {
            $monedas[$id] = new Currency($id);
        }

        return htmlspecialchars(JosraeditapedidosMotor::formatear($valor, $monedas[$id]), ENT_QUOTES, 'UTF-8');
    }

    public function pintarFactura($valor, $fila)
    {
        return (int) $valor ? (string) (int) $valor : '-';
    }

    /** Aquí solo se lista y se edita: las acciones genéricas de PrestaShop (borrar, crear…) no se atienden */
    public function initProcess()
    {
        parent::initProcess();
        if ($this->action !== 'reset_filters') {
            $this->action = null;
        }
        if (Tools::getIsset('updatejep') && $this->access('edit')) {
            $this->display = 'edit';
        }
        if ($this->display !== 'edit') {
            $this->display = null;
        }
    }

    /**
     * Desde 1.7.7, en cualquier listado de la tabla «order» PrestaShop cambia los enlaces de
     * editar por los de su propia ficha. Con otro nombre de tabla, llevan a este editor.
     */
    public function setHelperDisplay(Helper $helper)
    {
        parent::setHelperDisplay($helper);
        $helper->table = 'jep';
    }

    public function postProcess()
    {
        if (!$this->ajax && isset($_POST['jep_buscar'])) {
            $this->context->cookie->jep_q = trim(Tools::substr((string) Tools::getValue('jep_q'), 0, 100));
            Tools::redirectAdmin($this->module->getUrlPantalla());
        }

        return parent::postProcess();
    }

    public function initToolbar()
    {
        $this->toolbar_btn = array();
    }

    public function initToolbarTitle()
    {
        parent::initToolbarTitle();
        $this->toolbar_title = array($this->display === 'edit' ? 'Editar el pedido ' . (int) Tools::getValue('id_order') : 'Editar pedidos');
    }

    public function initPageHeaderToolbar()
    {
        parent::initPageHeaderToolbar();
        if ($this->display === 'edit') {
            $this->page_header_toolbar_btn['jep_volver'] = array(
                'href' => $this->module->getUrlPantalla(),
                'desc' => 'Volver al listado',
                'icon' => 'process-icon-back',
            );
        }
    }

    public function renderList()
    {
        $q = isset($this->context->cookie->jep_q) ? trim((string) $this->context->cookie->jep_q) : '';
        if ($q !== '') {
            $como = '\'%' . pSQL(str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $q)) . '%\'';
            $n = ctype_digit($q) && Tools::strlen($q) < 10 ? (int) $q : 0;
            $this->_where .= ' AND (' . ($n ? 'a.id_order = ' . $n . ' OR a.invoice_number = ' . $n . ' OR ' : '') . 'a.reference LIKE ' . $como . '
                OR c.email LIKE ' . $como . ' OR c.company LIKE ' . $como . ' OR ad.company LIKE ' . $como . '
                OR CONCAT(c.firstname, \' \', c.lastname) LIKE ' . $como . '
                OR a.id_order IN (SELECT od.id_order FROM `' . _DB_PREFIX_ . 'order_detail` od WHERE od.product_name LIKE ' . $como . ' OR od.product_reference LIKE ' . $como . '))';
        }
        $this->context->smarty->assign(array('jep_url' => $this->module->getUrlPantalla(), 'jep_q' => $q));

        return $this->context->smarty->fetch($this->module->getLocalPath() . 'views/templates/admin/buscador.tpl') . parent::renderList();
    }

    public function renderForm()
    {
        if (!$this->access('edit')) {
            return '';
        }
        $this->context->smarty->assign(array(
            'jep_id' => (int) Tools::getValue('id_order'),
            'jep_ajax' => $this->module->getUrlPantalla(array('ajax' => 1, 'action' => 'hacer')),
            'jep_editar' => $this->module->getUrlPantalla(array('updatejep' => 1)),
            'jep_base' => _MODULE_DIR_ . $this->module->name . '/views/',
            'jep_version' => $this->module->version,
        ));

        return $this->context->smarty->fetch($this->module->getLocalPath() . 'views/templates/admin/editor.tpl');
    }

    /* ------------------------------ AJAX ------------------------------ */

    public function ajaxProcessHacer()
    {
        ob_start();
        try {
            if (!$this->access('edit')) {
                throw new Exception('Tu perfil no tiene permiso para editar pedidos. Se da en Parámetros avanzados > Equipo > Permisos, en «Editar pedidos».');
            }
            // Se lee tal cual: Tools::getValue quita las barras y estropearía el JSON
            $d = isset($_POST['datos']) ? json_decode((string) $_POST['datos'], true) : array();
            if (!is_array($d)) {
                throw new Exception('Los datos han llegado incompletos al servidor. Recarga la página e inténtalo otra vez.');
            }
            $r = $this->hacer((string) Tools::getValue('op'), (int) Tools::getValue('id_order'), $d);
            $r['ok'] = 1;
        } catch (Exception $e) {
            $r = array('ok' => 0, 'error' => $e->getMessage());
        } catch (Throwable $e) {
            $r = array('ok' => 0, 'error' => $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        }
        while (ob_get_level() > 0 && @ob_end_clean()) {
            continue;
        }
        header('Content-Type: application/json; charset=utf-8');
        die(json_encode($r, JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    protected static function de(array $d, $clave, $defecto = '')
    {
        return isset($d[$clave]) ? $d[$clave] : $defecto;
    }

    /** Datos frescos del pedido para repintar la pantalla */
    protected function fresco($idOrder, array $avisos = array(), $hecho = '')
    {
        return array('datos' => JosraeditapedidosDatos::pedido(new JosraeditapedidosMotor($idOrder)), 'avisos' => array_values($avisos), 'hecho' => $hecho);
    }

    protected function hacer($op, $idOrder, array $d)
    {
        if ($op === 'clientes') {
            return array('lista' => JosraeditapedidosDatos::buscarCliente(trim((string) self::de($d, 'q'))));
        }
        if ($op === 'direcciones') {
            return array('lista' => JosraeditapedidosDatos::direcciones((int) self::de($d, 'id_cliente', 0)));
        }

        // Al crearse deja el contexto en la tienda, moneda y cliente del pedido
        $m = new JosraeditapedidosMotor($idOrder);
        switch ($op) {
            case 'cargar':
                return $this->fresco($idOrder);

            case 'prever':
                $p = $m->plan($d);

                return array(
                    'cambios' => $p['cambios'], 'avisos' => $p['avisos'], 'viejo' => $p['viejo'], 'nuevo' => $p['nuevo'],
                    'pagado_antes' => $p['pagado_antes'], 'pagado' => $p['pagado'],
                );

            case 'guardar':
                if ((string) self::de($d, 'sello') !== JosraeditapedidosHistorial::huella($m->copia)) {
                    throw new Exception('El pedido ha cambiado mientras lo editabas (otro empleado, un pago u otro módulo). No se ha guardado nada: recarga la página y repite los cambios.');
                }
                $avisos = $m->guardar($d);
                $hecho = 'Pedido guardado.';
                if (!empty($d['correo'])) {
                    try {
                        JosraeditapedidosAcciones::correo($idOrder, trim((string) self::de($d, 'mensaje')));
                        $hecho = 'Pedido guardado y correo enviado al cliente.';
                    } catch (Exception $e) {
                        $avisos[] = 'El pedido está guardado, pero el correo no ha salido: ' . $e->getMessage();
                    }
                }

                return $this->fresco($idOrder, $avisos, $hecho);

            case 'productos':
                return array('lista' => JosraeditapedidosDatos::buscarProducto(trim((string) self::de($d, 'q')), (int) $m->order->id_shop));

            case 'producto':
                return JosraeditapedidosDatos::infoProducto($m, (int) self::de($d, 'id', 0), (int) self::de($d, 'id_attr', 0), (string) self::de($d, 'nombre'));

            case 'porte':
                return array('porte' => JosraeditapedidosDatos::porte($m, (int) self::de($d, 'id_carrier', 0)));

            case 'borrar_documento':
                $id = (int) self::de($d, 'id', 0);
                switch ((string) self::de($d, 'tipo')) {
                    case 'factura':
                        return $this->fresco($idOrder, JosraeditapedidosFacturas::borrarFactura($m->order, $id), 'Factura borrada. Su número queda libre.');
                    case 'albaran':
                        return $this->fresco($idOrder, JosraeditapedidosFacturas::borrarAlbaran($m->order, $id), 'Albarán borrado.');
                    case 'abono':
                        return $this->fresco($idOrder, JosraeditapedidosFacturas::borrarAbono($m->order, $id), 'Abono borrado.');
                }
                throw new Exception('Documento no reconocido.');

            case 'factura':
                $avisos = JosraeditapedidosFacturas::generar($m->order, (int) self::de($d, 'numero', 0), JosraeditapedidosMotor::fecha(self::de($d, 'fecha'), 'La fecha de la factura'));

                return $this->fresco($idOrder, $avisos, 'Factura generada.');

            case 'estado':
                JosraeditapedidosAcciones::cambiarEstado($m->order, (int) self::de($d, 'id', 0), !empty($d['correo']));

                return $this->fresco($idOrder, array(), 'Estado cambiado.');

            case 'borrar_estado':
                JosraeditapedidosAcciones::borrarEstado($m->order, (int) self::de($d, 'id', 0));

                return $this->fresco($idOrder, array(), 'Estado quitado del historial.');

            case 'deshacer':
                $avisos = JosraeditapedidosHistorial::deshacer($idOrder, (int) self::de($d, 'id', 0));

                return $this->fresco($idOrder, $avisos, 'Cambio deshecho.');

            case 'duplicar':
                return JosraeditapedidosAcciones::duplicar($m, (int) self::de($d, 'estado', 0), !empty($d['stock']));

            case 'correo':
                JosraeditapedidosAcciones::correo($idOrder, trim((string) self::de($d, 'mensaje')));

                return $this->fresco($idOrder, array(), 'Correo enviado al cliente.');
        }
        throw new Exception('Acción no reconocida.');
    }
}

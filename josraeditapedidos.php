<?php
/**
 * Editar pedidos: pantalla propia para buscar y editar pedidos, sin tocar la
 * lista ni la ficha de pedidos de PrestaShop.
 *
 * Compatible con PrestaShop 1.7 a 9.2.
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/JosraeditapedidosUpdater.php';
require_once dirname(__FILE__) . '/classes/JosraeditapedidosHistorial.php';
require_once dirname(__FILE__) . '/classes/JosraeditapedidosFacturas.php';
require_once dirname(__FILE__) . '/classes/JosraeditapedidosMotor.php';
require_once dirname(__FILE__) . '/classes/JosraeditapedidosDatos.php';
require_once dirname(__FILE__) . '/classes/JosraeditapedidosAcciones.php';

class Josraeditapedidos extends Module
{
    const CONTROLADOR = 'AdminJosraeditapedidos';

    public function __construct()
    {
        $this->name = 'josraeditapedidos';
        $this->tab = 'administration';
        $this->version = '1.0.0';
        $this->author = 'josra';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = array('min' => '1.7.0.0', 'max' => _PS_VERSION_);

        parent::__construct();

        $this->displayName = $this->l('Editar pedidos');
        $this->description = $this->l('Busca y edita cualquier pedido desde una pantalla propia: productos, precios, impuestos, envío, pagos, direcciones y facturas.');
        $this->confirmUninstall = $this->l('¿Desinstalar? Se borrará el historial de cambios del módulo. Los pedidos se quedan como están.');
    }

    public function getHooksPropios()
    {
        return array('displayBackOfficeTop', 'actionSetInvoice');
    }

    public function install()
    {
        return parent::install()
            && $this->instalarTablas()
            && $this->asegurarPestana()
            && $this->registrarHooks()
            && $this->getUpdater()->registerHooks()
            && Configuration::updateGlobalValue('JOSRAEDITAPEDIDOS_AUTO', 0)
            && Configuration::updateGlobalValue('JOSRAEDITAPEDIDOS_STOCK', 1);
    }

    public function uninstall()
    {
        $this->getUpdater()->notifyUninstall();

        JosraeditapedidosFacturas::soltarNumeroPreparado();
        foreach (array('UPD_TS', 'UPD_INFO', 'UPD_SU', 'UPD_LT', 'AUTO', 'STOCK') as $clave) {
            Configuration::deleteByName('JOSRAEDITAPEDIDOS_' . $clave);
        }
        $idTab = (int) Tab::getIdFromClassName(self::CONTROLADOR);
        if ($idTab) {
            $tab = new Tab($idTab);
            $tab->delete();
        }
        foreach (array('log', 'libre', 'nota') as $tabla) {
            Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'josraeditapedidos_' . $tabla . '`');
        }

        return parent::uninstall();
    }

    public function instalarTablas()
    {
        $p = _DB_PREFIX_ . 'josraeditapedidos_';
        $fin = ' ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4';
        $ok = true;
        $ok = Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . $p . 'log` (
            `id_log` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `id_order` INT UNSIGNED NOT NULL,
            `id_employee` INT UNSIGNED NOT NULL DEFAULT 0,
            `tipo` VARCHAR(20) NOT NULL,
            `resumen` MEDIUMTEXT NOT NULL,
            `antes` LONGTEXT NULL,
            `huella` VARCHAR(40) NOT NULL DEFAULT \'\',
            `stock` MEDIUMTEXT NULL,
            `total_antes` DECIMAL(20,6) NOT NULL DEFAULT 0,
            `total_despues` DECIMAL(20,6) NOT NULL DEFAULT 0,
            `deshecho` TINYINT(1) NOT NULL DEFAULT 0,
            `date_add` DATETIME NOT NULL,
            PRIMARY KEY (`id_log`),
            KEY `id_order` (`id_order`)
        )' . $fin) && $ok;
        $ok = Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . $p . 'libre` (
            `id_libre` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `id_shop` INT UNSIGNED NOT NULL DEFAULT 1,
            `numero` INT UNSIGNED NOT NULL,
            `anio` SMALLINT UNSIGNED NOT NULL,
            `fecha_factura` DATETIME NOT NULL,
            `id_order` INT UNSIGNED NOT NULL,
            `id_employee` INT UNSIGNED NOT NULL DEFAULT 0,
            `date_add` DATETIME NOT NULL,
            PRIMARY KEY (`id_libre`),
            KEY `numero` (`numero`)
        )' . $fin) && $ok;
        $ok = Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . $p . 'nota` (
            `id_order` INT UNSIGNED NOT NULL,
            `nota` TEXT NOT NULL,
            PRIMARY KEY (`id_order`)
        )' . $fin) && $ok;

        return $ok;
    }

    /** Controlador oculto (sin entrada en el menú), colgado de Pedidos para poder dar permisos por perfil */
    public function asegurarPestana()
    {
        if ((int) Tab::getIdFromClassName(self::CONTROLADOR)) {
            return true;
        }
        $tab = new Tab();
        $tab->active = 0;
        $tab->class_name = self::CONTROLADOR;
        $tab->module = $this->name;
        $tab->id_parent = (int) Tab::getIdFromClassName('AdminParentOrders');
        $tab->name = array();
        foreach (Language::getLanguages(false) as $lang) {
            $tab->name[(int) $lang['id_lang']] = 'Editar pedidos';
        }

        return (bool) $tab->add();
    }

    public function registrarHooks()
    {
        $ok = true;
        foreach ($this->getHooksPropios() as $hook) {
            if (!$this->isRegisteredInHook($hook)) {
                $ok = $this->registerHook($hook) && $ok;
            }
        }

        return $ok;
    }

    public function getUpdater()
    {
        return new JosraeditapedidosUpdater($this);
    }

    /** Aviso periódico al servidor de actualizaciones (solo en el back-office) */
    public function hookActionAdminControllerSetMedia($params)
    {
        $this->getUpdater()->maybePing();
    }

    /** PS 8.1+: la versión nueva aparece en Gestor de módulos > Actualizaciones */
    public function hookActionListModules($params)
    {
        return $this->getUpdater()->getNativeModuleList();
    }

    /** URL completa de la pantalla de pedidos del módulo */
    public function getUrlPantalla($extra = array())
    {
        return Context::getContext()->link->getAdminLink(self::CONTROLADOR, true, array(), $extra);
    }

    /** Botón «Editar pedidos» en la barra superior del back-office */
    public function hookDisplayBackOfficeTop($params)
    {
        static $pintado = false;
        $empleado = $this->context->employee;
        if ($pintado || !$empleado || !$empleado->id) {
            return '';
        }
        $idTab = (int) Tab::getIdFromClassName(self::CONTROLADOR);
        $acceso = $idTab ? Profile::getProfileAccess((int) $empleado->id_profile, $idTab) : false;
        if (!$acceso || empty($acceso['view'])) {
            return '';
        }
        $pintado = true;
        $this->context->smarty->assign('jep_url', $this->getUrlPantalla());

        return $this->context->smarty->fetch(_PS_MODULE_DIR_ . $this->name . '/views/templates/hook/boton.tpl');
    }

    /** Con el reparto automático activo, prepara el siguiente número libre después de cada factura */
    public function hookActionSetInvoice($params)
    {
        $idShop = isset($params['Order']) ? (int) $params['Order']->id_shop : (int) $this->context->shop->id;
        JosraeditapedidosFacturas::prepararNumeroLibre($idShop);
    }

    /** URL de la configuración, válida para GET y POST en todas las versiones */
    public function getModuleUrl()
    {
        if (version_compare(_PS_VERSION_, '9.0.0', '>=')) {
            return $this->context->link->getAdminLink('AdminModules', true, array(
                'route' => 'admin_module_configure_action',
                'module_name' => $this->name,
            ));
        }

        return Tools::getShopDomainSsl(true) . __PS_BASE_URI__ . basename(_PS_ADMIN_DIR_)
            . '/index.php?controller=AdminModules&configure=' . $this->name
            . '&token=' . Tools::getAdminTokenLite('AdminModules');
    }

    public function getContent()
    {
        $updater = $this->getUpdater();
        $output = $updater->processRequest();

        // Por si el módulo se ha subido por FTP sin reinstalar
        $this->instalarTablas();
        $this->asegurarPestana();
        $this->registrarHooks();

        if (Tools::isSubmit('submitJosraeditapedidos')) {
            Configuration::updateGlobalValue('JOSRAEDITAPEDIDOS_STOCK', (int) (bool) Tools::getValue('JOSRAEDITAPEDIDOS_STOCK'));
            $auto = (int) (bool) Tools::getValue('JOSRAEDITAPEDIDOS_AUTO');
            Configuration::updateGlobalValue('JOSRAEDITAPEDIDOS_AUTO', $auto);
            if ($auto) {
                foreach (Shop::getShops(false, null, true) as $idShop) {
                    JosraeditapedidosFacturas::prepararNumeroLibre((int) $idShop);
                }
            } else {
                JosraeditapedidosFacturas::soltarNumeroPreparado();
            }
            $output .= $this->displayConfirmation($this->l('Ajustes guardados.'));
        }

        $this->context->smarty->assign(array(
            'jep_url' => $this->getUrlPantalla(),
            'jep_libres' => JosraeditapedidosFacturas::getLibres(),
        ));
        $ayuda = $this->context->smarty->fetch(_PS_MODULE_DIR_ . $this->name . '/views/templates/admin/configurar.tpl');

        $info = $updater->getInfo();
        $panel = $updater->renderPanel();
        $cuerpo = $ayuda . $this->renderFormulario();

        return !empty($info['update_available']) ? $output . $panel . $cuerpo : $output . $cuerpo . $panel;
    }

    protected function renderFormulario()
    {
        $interruptor = array(
            array('id' => 'on', 'value' => 1, 'label' => $this->l('Sí')),
            array('id' => 'off', 'value' => 0, 'label' => $this->l('No')),
        );
        $form = array('form' => array(
            'legend' => array('title' => $this->l('Ajustes'), 'icon' => 'icon-cogs'),
            'input' => array(
                array(
                    'type' => 'switch',
                    'name' => 'JOSRAEDITAPEDIDOS_STOCK',
                    'label' => $this->l('Mover el stock al editar'),
                    'desc' => $this->l('Valor inicial de la casilla de cada pedido. Al cambiar cantidades, añadir o quitar productos, el stock se ajusta. En pedidos cancelados o con error de pago nunca se mueve.'),
                    'is_bool' => true,
                    'values' => $interruptor,
                ),
                array(
                    'type' => 'switch',
                    'name' => 'JOSRAEDITAPEDIDOS_AUTO',
                    'label' => $this->l('Usar solos los números de factura libres'),
                    'desc' => $this->l('Si está activo, la siguiente factura que cree la tienda, del pedido que sea, usa el número libre más bajo. Si no, tú eliges el número libre al generar la factura desde el editor. El último número siempre lo reutiliza PrestaShop solo.'),
                    'is_bool' => true,
                    'values' => $interruptor,
                ),
            ),
            'submit' => array('title' => $this->l('Guardar')),
        ));

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = $this->getModuleUrl();
        $helper->submit_action = 'submitJosraeditapedidos';
        $helper->default_form_language = (int) $this->context->language->id;
        $helper->fields_value = array(
            'JOSRAEDITAPEDIDOS_STOCK' => (int) Configuration::getGlobalValue('JOSRAEDITAPEDIDOS_STOCK'),
            'JOSRAEDITAPEDIDOS_AUTO' => (int) Configuration::getGlobalValue('JOSRAEDITAPEDIDOS_AUTO'),
        );

        return $helper->generateForm(array($form));
    }
}

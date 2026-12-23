/**
 * Editor de pedidos. Los importes que mandan son los que calcula el servidor
 * («prever»); aquí solo se convierten precios con y sin impuestos al escribir.
 *
 * @author josra
 */
(function () {
  'use strict';

  var raiz = document.getElementById('jep');
  if (!raiz) { return; }
  var cuerpo = document.getElementById('jep-cuerpo');
  var mensajes = document.getElementById('jep-mensajes');
  var idPedido = raiz.getAttribute('data-id');

  var D = null;      // datos del pedido tal como están guardados
  var E = null;      // lo que se está editando
  var tocado = false;
  var ocupado = false;
  var turno = 0;
  var reloj = null;
  var relojBusca = null;

  /* ------------------------------ Utilidades ------------------------------ */

  function esc(t) {
    return String(t === null || t === undefined ? '' : t).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function $(sel) { return raiz.querySelector(sel); }

  /** Admite 12.50, 12,50 y 1.234,56, igual que el servidor */
  function num(v) {
    var t = String(v === null || v === undefined ? '' : v).replace(/[\s\u00a0]/g, '');
    if (t.indexOf(',') !== -1) { t = t.replace(/\./g, '').replace(',', '.'); }
    if (t === '') { return 0; }
    return Number(t);
  }
  function red(n, d) {
    var f = Math.pow(10, d);
    return Math.round((n + (n >= 0 ? 1e-9 : -1e-9)) * f) / f;
  }
  /** Número para un campo: como mínimo 2 decimales y como máximo max */
  function campo(v, max) {
    if (typeof v === 'string' && isNaN(num(v))) { return v; }
    var t = red(num(v), max).toFixed(max);
    while (t.length - t.indexOf('.') - 1 > 2 && t.charAt(t.length - 1) === '0') { t = t.slice(0, -1); }
    return t.replace('.', ',');
  }
  function dinero(n) {
    if (isNaN(n)) { return '-'; }
    var p = red(Math.abs(n), 2).toFixed(2).split('.');
    return (red(n, 2) < 0 ? '-' : '') + p[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ',' + p[1] + ' ' + D.iso;
  }
  function fechaHora(t) {
    var m = /^(\d{4})-(\d\d)-(\d\d)[ T](\d\d:\d\d)/.exec(t || '');
    return m ? m[3] + '/' + m[2] + '/' + m[1] + ' ' + m[4] : '';
  }
  function sel(v, actual) { return ' value="' + esc(v) + '"' + (String(v) === String(actual) ? ' selected' : ''); }
  function alerta(tipo, texto) {
    return '<div class="alert alert-' + tipo + '">' + esc(texto) + '</div>';
  }
  function avisar(tipo, textos, html) {
    var t = '';
    for (var i = 0; i < textos.length; i++) { if (textos[i]) { t += alerta(tipo, textos[i]); } }
    mensajes.innerHTML = t + (html || '');
    if (t || html) { mensajes.scrollIntoView({ block: 'center' }); }
  }

  function pedir(op, datos) {
    return fetch(raiz.getAttribute('data-ajax') + '&op=' + encodeURIComponent(op) + '&id_order=' + encodeURIComponent(idPedido), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest' },
      body: 'datos=' + encodeURIComponent(JSON.stringify(datos || {}))
    }).then(function (r) {
      return r.text().then(function (t) {
        var j;
        try { j = JSON.parse(t); } catch (e) {
          throw new Error(r.status >= 500
            ? 'El servidor ha fallado (error ' + r.status + '). Mira el registro de errores de PHP.'
            : 'La sesión del panel ha caducado o el servidor ha cortado la petición (código ' + r.status + '). Recarga la página.');
        }
        if (!j.ok) { throw new Error(j.error || 'El servidor no ha dicho el motivo del fallo.'); }
        return j;
      });
    }, function () {
      throw new Error('No hay conexión con el servidor. Revisa la conexión y vuelve a intentarlo.');
    });
  }

  /* ------------------------------ Estado ------------------------------ */

  function empezar(datos) {
    D = datos;
    tocado = false;
    ++turno;
    clearTimeout(reloj);
    E = {
      lineas: D.lineas.map(function (l) {
        var c = {};
        for (var k in l) { c[k] = l[k]; }
        c.precio = 0;
        c.modo = 'base';
        return c;
      }),
      borradas: [],
      envio: {
        id_carrier: D.envio.id_carrier, te: D.envio.te, ti: D.envio.ti, iva: D.envio.iva, seguimiento: D.envio.seguimiento,
        fecha: D.envio.fecha, peso: D.envio.peso, tocado: 0, modo: 'base', peso_tocado: 0
      },
      envoltorio: { te: D.envoltorio.te, ti: D.envoltorio.ti, tocado: 0 },
      descuentos: D.descuentos.map(function (d) { return { id: d.id, nombre: d.nombre, valor: d.valor, tipo: 'e' }; }),
      dto_borrados: [],
      pagos: D.pagos.map(function (p) { return { id: p.id, importe: p.importe, metodo: p.metodo, trans: p.trans, fecha: p.fecha, moneda: p.moneda }; }),
      pagos_borrados: [],
      cliente: D.cliente,
      direcciones: D.direcciones,
      datos: {
        fecha: D.fecha, referencia: D.referencia, forma_pago: D.forma_pago, modulo_pago: D.modulo_pago, nota: D.nota,
        dir_envio: { id: D.dir_envio, editada: 0, guardar: 0, campos: {} },
        dir_factura: { id: D.dir_factura, editada: 0, guardar: 0, campos: {} }
      }
    };
    pintar();
  }

  function impuesto(clave) {
    for (var i = 0; i < D.iva.length; i++) { if (D.iva[i].clave === clave) { return D.iva[i]; } }
    return { clave: clave, tasa: 0, nombre: 'Sin impuestos' };
  }
  function anadirImpuesto(o) {
    for (var i = 0; i < D.iva.length; i++) { if (D.iva[i].clave === o.clave) { return; } }
    D.iva.push(o);
  }

  function calcularLinea(l) {
    var f = 1 + impuesto(l.iva).tasa / 100, fe = 1 + l.eco_tasa / 100, dto = num(l.dto), te;
    if (l.modo === 'final') {
      te = (num(l.final) - l.eco * fe) / f + l.eco;
      l.base = dto >= 100 ? 0 : te / (1 - dto / 100);
    } else {
      te = num(l.base) * (1 - dto / 100);
      var eco = te > 0 ? l.eco : 0;
      l.final = (te - eco) * f + eco * fe;
    }
    l.te = te;
  }

  function envio() {
    var c = {
      stock: $('#jep-stock') && $('#jep-stock').checked ? 1 : 0,
      lineas: E.lineas.map(function (l) {
        return {
          id: l.id, id_product: l.id_product, id_attr: l.id_attr || 0, nombre: l.nombre, ref: l.ref, ref_prov: l.ref_prov, peso: l.peso,
          cant: l.cant, iva: l.iva, precio: l.precio, modo: l.modo, base: l.base, final: l.final, dto: l.dto
        };
      }),
      borradas: E.borradas, envio: E.envio, envoltorio: E.envoltorio, descuentos: E.descuentos, dto_borrados: E.dto_borrados,
      pagos: E.pagos, pagos_borrados: E.pagos_borrados, datos: E.datos, sello: D.sello
    };
    c.datos.id_cliente = E.cliente.id;
    return c;
  }

  /* ------------------------------ Pintar ------------------------------ */

  function panel(titulo, icono, dentro, id) {
    return '<div class="panel"' + (id ? ' id="' + id + '"' : '') + '><div class="panel-heading"><i class="icon-' + icono + '"></i> ' + titulo + '</div>' + dentro + '</div>';
  }
  function entrada(ruta, valor, clase, extra) {
    return '<input type="text" class="form-control ' + (clase || '') + '" data-c="' + ruta + '" value="' + esc(valor) + '" ' + (extra || '') + '>';
  }
  function etiqueta(texto, dentro, ancho) {
    return '<div class="col-md-' + (ancho || 6) + ' jep-linea-datos"><label>' + texto + '</label>' + dentro + '</div>';
  }
  function selectIva(ruta, actual) {
    var h = '<select class="form-control" data-c="' + ruta + '">';
    var esta = false;
    D.iva.forEach(function (o) {
      esta = esta || o.clave === actual;
      h += '<option' + sel(o.clave, actual) + '>' + esc(o.nombre) + '</option>';
    });
    return h + (esta ? '' : '<option' + sel(actual, actual) + '>Sin impuestos</option>') + '</select>';
  }

  function pintar() {
    var h = '';
    var avisos = '';
    if (D.fs) { avisos += alerta('warning', 'Este pedido ya tiene albarán en FacturaScripts (id ' + D.fs + '). Lo que cambies aquí no llega allí: corrígelo también en FacturaScripts.'); }
    if (D.factura.tiene) { avisos += alerta('info', 'El pedido tiene factura. Puedes editarlo igual: la factura se recalcula y conserva su número y su fecha.'); }
    h += avisos;
    h += '<p><strong>Pedido ' + D.id + '</strong> · ' + esc(D.referencia) + ' · ' + esc(D.fecha_txt) + ' · ' + esc(D.cliente.nombre)
      + ' · <a href="' + esc(D.url_ficha) + '" target="_blank" rel="noopener">Abrir la ficha de PrestaShop</a></p>';
    h += panel('Productos', 'shopping-cart', '<div id="jep-lineas"></div>'
      + '<div class="jep-busca"><input type="text" class="form-control" id="jep-busca-producto" autocomplete="off" placeholder="Añadir producto: nombre, referencia, EAN o ID"><div class="jep-lista" id="jep-lista-producto" style="display:none"></div></div>');
    h += '<div class="row"><div class="col-lg-6">'
      + panel('Envío y envoltorio', 'truck', '<div id="jep-envio"></div>')
      + panel('Descuentos', 'tag', '<div id="jep-descuentos"></div>')
      + panel('Pagos', 'money', '<div id="jep-pagos"></div>')
      + '</div><div class="col-lg-6">'
      + panel('Cliente y direcciones', 'user', '<div id="jep-cliente"></div>')
      + panel('Datos del pedido', 'file', '<div id="jep-datos"></div>')
      + '</div></div>';
    h += '<div class="panel" id="jep-resumen"><div class="row"><div class="col-md-3"><table class="jep-totales" style="width:100%"><tbody id="jep-totales"></tbody></table></div>'
      + '<div class="col-md-5" id="jep-plan"></div><div class="col-md-4">'
      + (D.mueve_stock ? '<div class="checkbox"><label><input type="checkbox" id="jep-stock"' + (D.stock_defecto ? ' checked' : '') + '> Ajustar el stock</label></div>'
        : '<p class="jep-ayuda">El stock no se mueve: el pedido está cancelado, con error de pago, o la tienda no lleva stock.</p>')
      + '<div class="checkbox"><label><input type="checkbox" id="jep-correo"> Avisar al cliente por correo al guardar</label></div>'
      + '<textarea class="form-control" id="jep-mensaje" rows="2" style="display:none" placeholder="Mensaje para el cliente (opcional)"></textarea>'
      + '<p style="margin:8px 0 0"><button type="button" class="btn btn-primary" data-a="guardar" disabled><i class="icon-save"></i> Guardar cambios</button> '
      + '<button type="button" class="btn btn-default" data-a="descartar" disabled>Descartar</button></p></div></div></div>';
    h += '<div class="row"><div class="col-lg-6">' + panel('Facturas, albaranes y abonos', 'file-text', pintarDocumentos())
      + panel('Duplicar pedido y correo', 'copy', pintarOtras()) + '</div><div class="col-lg-6">'
      + panel('Estado', 'time', pintarEstados()) + panel('Historial de cambios', 'list', pintarHistorial()) + '</div></div>';
    cuerpo.innerHTML = h;
    pintarLineas();
    pintarEnvio();
    pintarDescuentos();
    pintarPagos();
    pintarCliente();
    pintarDatos();
    pintarResumen(null);
  }

  function pintarLineas() {
    var h = '<div class="table-responsive"><table class="table jep-lineas"><thead><tr><th>Producto</th><th>Cantidad</th><th>Precio sin imp.</th><th>Dto. %</th><th>Impuestos</th><th>Precio final con imp.</th><th class="text-right">Total</th><th></th></tr></thead><tbody>';
    E.lineas.forEach(function (l, i) {
      var r = 'lineas.' + i + '.';
      var fuera = l.id && E.borradas.indexOf(l.id) !== -1;
      h += '<tr class="' + (fuera ? 'jep-borrada' : '') + '"><td class="jep-nombre">' + entrada(r + 'nombre', l.nombre, '', fuera ? 'disabled' : '')
        + '<div class="jep-extra">' + entrada(r + 'ref', l.ref, '', 'placeholder="Referencia" title="Referencia"') + entrada(r + 'ref_prov', l.ref_prov, '', 'placeholder="Ref. proveedor" title="Referencia de proveedor"')
        + entrada(r + 'peso', String(l.peso).replace('.', ','), 'jep-num', 'placeholder="Peso" title="Peso por unidad (kg)"') + '</div>'
        + '<span class="jep-ayuda">Stock: ' + l.stock + (l.gastadas ? ' · ' + l.gastadas + ' abonadas o devueltas' : '') + (l.personalizado ? ' · personalizado' : '') + (l.eco ? ' · ecotasa ' + campo(l.eco, 2) : '') + (l.id ? '' : ' · <strong>nuevo</strong>') + '</span></td>'
        + '<td>' + entrada(r + 'cant', l.cant, 'jep-num jep-cant', fuera ? 'disabled' : '') + '</td>'
        + '<td>' + entrada(r + 'base', campo(l.base, 4), 'jep-num', fuera ? 'disabled' : '') + '</td>'
        + '<td>' + entrada(r + 'dto', campo(l.dto, 4), 'jep-num', fuera ? 'disabled' : '') + '</td>'
        + '<td>' + selectIva(r + 'iva', l.iva) + '</td>'
        + '<td>' + entrada(r + 'final', campo(l.final, 2), 'jep-num', fuera ? 'disabled' : '') + '</td>'
        + '<td class="text-right" data-total="' + i + '">' + totalLinea(l) + '</td>'
        + '<td>' + (fuera ? '<button type="button" class="btn btn-default btn-sm" data-a="recuperar" data-i="' + i + '" title="Recuperar"><i class="icon-undo"></i></button>'
          : '<button type="button" class="btn btn-default btn-sm" data-a="quitar-linea" data-i="' + i + '" title="Quitar"><i class="icon-trash"></i></button>') + '</td></tr>';
    });
    $('#jep-lineas').innerHTML = h + '</tbody></table></div>';
  }
  function totalLinea(l) {
    var o = l.id ? D.lineas.filter(function (x) { return x.id === l.id; })[0] : null;
    if (o && !l.precio && l.iva === o.iva && num(l.cant) === o.cant) { return dinero(o.tot_ti); }
    return dinero(num(l.final) * num(l.cant));
  }

  function pintarEnvio() {
    var e = E.envio;
    var t = '<select class="form-control" data-c="envio.id_carrier">' + (e.id_carrier ? '' : '<option value="0" selected>Ninguno</option>');
    D.transportistas.forEach(function (c) { t += '<option' + sel(c.id, e.id_carrier) + '>' + esc(c.nombre) + '</option>'; });
    t += '</select>';
    var h = '<div class="row">' + etiqueta('Transportista', t, 8)
      + etiqueta('&nbsp;', '<button type="button" class="btn btn-default btn-block" data-a="porte" title="Pone el precio que daría la tienda a este pedido con este transportista">Poner su tarifa</button>', 4) + '</div>'
      + '<div class="row">' + etiqueta('Coste sin imp.', entrada('envio.te', campo(e.te, 2), 'jep-num'), 4) + etiqueta('Impuestos', selectIva('envio.iva', e.iva), 4)
      + etiqueta('Coste con imp.', entrada('envio.ti', campo(e.ti, 2), 'jep-num'), 4) + '</div>'
      + '<div class="row">' + etiqueta('Seguimiento', entrada('envio.seguimiento', e.seguimiento), 5)
      + etiqueta('Fecha', '<input type="datetime-local" class="form-control" data-c="envio.fecha" value="' + esc(e.fecha) + '"' + (D.envio.fecha ? '' : ' disabled') + '>', 4)
      + etiqueta('Peso (kg)', entrada('envio.peso', String(e.peso).replace('.', ','), 'jep-num', 'title="Si no lo tocas, se ajusta solo al cambiar productos"'), 3) + '</div>'
      + (D.envio.varios ? '<p class="jep-ayuda">El pedido tiene varios envíos: aquí se edita el último y los demás se respetan.</p>' : '')
      + '<div class="row">' + etiqueta('Envoltorio sin imp.', entrada('envoltorio.te', campo(E.envoltorio.te, 2), 'jep-num'))
      + etiqueta('Envoltorio con imp.', entrada('envoltorio.ti', campo(E.envoltorio.ti, 2), 'jep-num')) + '</div>';
    $('#jep-envio').innerHTML = h;
  }

  function pintarDescuentos() {
    var h = '<table class="table"><tbody>';
    E.descuentos.forEach(function (d, i) {
      h += '<tr><td>' + entrada('descuentos.' + i + '.nombre', d.nombre, '', 'placeholder="Nombre"') + '</td><td style="width:110px">' + entrada('descuentos.' + i + '.valor', campo(d.valor, 2), 'jep-num') + '</td><td style="width:120px">'
        + (d.id ? 'con imp.' : '<select class="form-control" data-c="descuentos.' + i + '.tipo"><option' + sel('e', d.tipo) + '>' + esc(D.iso) + '</option><option' + sel('p', d.tipo) + '>% de productos</option></select>')
        + '</td><td style="width:40px"><button type="button" class="btn btn-default btn-sm" data-a="quitar-descuento" data-i="' + i + '" title="Quitar"><i class="icon-trash"></i></button></td></tr>';
    });
    $('#jep-descuentos').innerHTML = h + '</tbody></table><button type="button" class="btn btn-default" data-a="mas-descuento"><i class="icon-plus"></i> Añadir descuento</button>';
  }

  function pintarPagos() {
    var h = '<div class="table-responsive"><table class="table"><thead><tr><th>Fecha</th><th>Forma de pago</th><th>Transacción</th><th>Importe</th><th></th></tr></thead><tbody>';
    E.pagos.forEach(function (p, i) {
      var r = 'pagos.' + i + '.';
      h += '<tr><td><input type="datetime-local" class="form-control" data-c="' + r + 'fecha" value="' + esc(p.fecha) + '"></td><td>' + entrada(r + 'metodo', p.metodo) + '</td><td>' + entrada(r + 'trans', p.trans)
        + '</td><td>' + entrada(r + 'importe', campo(p.importe, 2), 'jep-num') + (p.moneda ? '<span class="jep-ayuda">' + esc(p.moneda) + '</span>' : '')
        + '</td><td><button type="button" class="btn btn-default btn-sm" data-a="quitar-pago" data-i="' + i + '" title="Quitar"><i class="icon-trash"></i></button></td></tr>';
    });
    $('#jep-pagos').innerHTML = h + '</tbody></table></div><button type="button" class="btn btn-default" data-a="mas-pago"><i class="icon-plus"></i> Añadir pago</button> <span class="jep-ayuda">En negativo, una devolución. Solo se apunta: no mueve dinero en el banco ni en la pasarela.</span>';
  }

  var CAMPOS = [['company', 'Empresa'], ['vat_number', 'NIF-IVA'], ['firstname', 'Nombre'], ['lastname', 'Apellidos'], ['dni', 'DNI/NIF'], ['phone', 'Teléfono'], ['phone_mobile', 'Móvil'], ['address1', 'Dirección'], ['address2', 'Dirección (2)'], ['postcode', 'Código postal'], ['city', 'Ciudad'], ['id_country', 'País'], ['id_state', 'Provincia'], ['other', 'Otros datos']];

  function direccion(id) {
    for (var i = 0; i < E.direcciones.length; i++) { if (Number(E.direcciones[i].id) === Number(id)) { return E.direcciones[i]; } }
    return null;
  }
  function pintarDireccion(cual, titulo) {
    var d = E.datos[cual], a = direccion(d.id);
    var h = '<div class="jep-linea-datos"><label>' + titulo + '</label><div class="input-group"><select class="form-control" data-c="datos.' + cual + '.id">';
    if (!a) { h += '<option value="0" selected>Elige una dirección</option>'; }
    E.direcciones.forEach(function (x) { h += '<option' + sel(x.id, d.id) + '>' + esc(x.alias + ': ' + x.firstname + ' ' + x.lastname + ', ' + x.address1 + ', ' + x.city) + '</option>'; });
    h += '</select><span class="input-group-btn"><button type="button" class="btn btn-default" data-a="editar-direccion" data-i="' + cual + '"' + (a ? '' : ' disabled') + '>' + (d.editada ? 'No editar' : 'Editar') + '</button></span></div>';
    if (!d.editada) {
      if (a) {
        h += '<p class="jep-ayuda">' + esc([a.company, a.vat_number || a.dni, a.address1, a.address2, a.postcode + ' ' + a.city, a.provincia, a.pais, a.phone || a.phone_mobile].filter(function (x) { return x && String(x).trim(); }).join(' · ')) + '</p>';
      }
      return h + '</div>';
    }
    h += '<div class="row" style="margin-top:8px">';
    CAMPOS.forEach(function (c) {
      var r = 'datos.' + cual + '.campos.' + c[0], v = d.campos[c[0]], dentro;
      if (c[0] === 'id_country') {
        var esta = D.paises.some(function (p) { return p.id === Number(v); });
        dentro = '<select class="form-control" data-c="' + r + '">' + (esta ? '' : '<option' + sel(v, v) + '>' + esc(a.pais) + '</option>');
        D.paises.forEach(function (p) { dentro += '<option' + sel(p.id, v) + '>' + esc(p.nombre) + '</option>'; });
        dentro += '</select>';
      } else if (c[0] === 'id_state') {
        var pais = D.paises.filter(function (p) { return p.id === Number(d.campos.id_country); })[0];
        if (!pais || !pais.provincias.length) { return; }
        dentro = '<select class="form-control" data-c="' + r + '"><option value="0">Elige la provincia</option>';
        pais.provincias.forEach(function (p) { dentro += '<option' + sel(p[0], v) + '>' + esc(p[1]) + '</option>'; });
        dentro += '</select>';
      } else {
        dentro = entrada(r, v);
      }
      h += etiqueta(c[1], dentro);
    });
    return h + '</div><div class="checkbox"><label><input type="checkbox" data-c="datos.' + cual + '.guardar"' + (d.guardar ? ' checked' : '') + '> Guardarla también en las direcciones del cliente</label></div>'
      + '<p class="jep-ayuda">Se guarda como dirección nueva: los demás pedidos que usan la anterior no cambian.</p></div>';
  }
  function pintarCliente() {
    var c = E.cliente;
    $('#jep-cliente').innerHTML = '<p><strong>' + esc(c.nombre) + '</strong>' + (c.empresa ? ' (' + esc(c.empresa) + ')' : '') + ' · ' + esc(c.email) + '</p>'
      + '<div class="jep-busca jep-linea-datos"><input type="text" class="form-control" id="jep-busca-cliente" autocomplete="off" placeholder="Cambiar de cliente: nombre, correo, empresa o ID"><div class="jep-lista" id="jep-lista-cliente" style="display:none"></div></div>'
      + pintarDireccion('dir_envio', 'Dirección de envío') + pintarDireccion('dir_factura', 'Dirección de facturación');
  }

  function pintarDatos() {
    var d = E.datos;
    var m = '<select class="form-control" data-c="datos.modulo_pago">';
    D.modulos_pago.forEach(function (x) { m += '<option' + sel(x, d.modulo_pago) + '>' + esc(x) + '</option>'; });
    $('#jep-datos').innerHTML = '<div class="row">' + etiqueta('Fecha', '<input type="datetime-local" class="form-control" data-c="datos.fecha" value="' + esc(d.fecha) + '">') + etiqueta('Referencia', entrada('datos.referencia', d.referencia))
      + etiqueta('Forma de pago', entrada('datos.forma_pago', d.forma_pago)) + etiqueta('Módulo de pago', m + '</select>')
      + etiqueta('Nota interna (el cliente no la ve)', '<textarea class="form-control" rows="3" data-c="datos.nota">' + esc(d.nota) + '</textarea>', 12) + '</div>';
  }

  function boton(a, texto, extra, clase) {
    return '<button type="button" class="btn ' + (clase || 'btn-default') + '" data-a="' + a + '" ' + (extra || '') + '>' + texto + '</button>';
  }
  function pintarDocumentos() {
    var h = '';
    if (D.documentos.length) {
      h += '<table class="table"><tbody>';
      D.documentos.forEach(function (d) {
        h += '<tr><td><strong>' + esc(d.nombre) + '</strong></td><td>' + esc(d.fecha) + '</td><td class="text-right">' + (d.importe === null ? '' : dinero(d.importe)) + '</td><td class="text-right"><a class="btn btn-default btn-sm" target="_blank" rel="noopener" href="' + esc(d.url) + '"><i class="icon-download"></i> PDF</a> '
          + boton('borrar-documento', '<i class="icon-trash"></i> Borrar', 'data-tipo="' + d.tipo + '" data-i="' + d.id + '" data-nombre="' + esc(d.nombre) + '"', 'btn-default btn-sm') + '</td></tr>';
      });
      h += '</tbody></table>';
    } else {
      h += '<p>Este pedido no tiene documentos.</p>';
    }
    if (!D.factura.tiene && D.factura.activas) {
      h += '<div class="row">' + etiqueta('Número de factura', '<select class="form-control" id="jep-numero"><option value="0">El siguiente (' + D.factura.siguiente + ')</option>'
        + D.factura.libres.map(function (l) { return '<option value="' + Number(l.numero) + '" data-fecha="' + esc(String(l.fecha_factura).slice(0, 16).replace(' ', 'T')) + '">' + Number(l.numero) + ' · libre, era del ' + esc(l.fecha) + '</option>'; }).join('') + '</select>', 5)
        + etiqueta('Fecha', '<input type="datetime-local" class="form-control" id="jep-fecha-factura" value="' + esc(D.factura.ahora) + '">', 4) + etiqueta('&nbsp;', boton('factura', 'Generar factura', '', 'btn-default btn-block'), 3) + '</div>'
        + (D.factura.libres.length ? '<p class="jep-ayuda">Al elegir un número libre se pone la fecha que tenía, para que la numeración siga en orden. Puedes cambiarla.</p>' : '');
    }
    return h;
  }

  function opcionesEstado(actual, vacio) {
    return (vacio ? '<option value="0">' + vacio + '</option>' : '') + D.estados.map(function (e) { return '<option' + sel(e.id, actual) + '>' + esc(e.nombre) + '</option>'; }).join('');
  }
  function pintarEstados() {
    var h = '<div class="row">' + etiqueta('Estado del pedido', '<select class="form-control" id="jep-estado">' + opcionesEstado(D.estado) + '</select>', 8) + etiqueta('&nbsp;', boton('estado', 'Cambiar', '', 'btn-default btn-block'), 4) + '</div>'
      + '<div class="checkbox"><label><input type="checkbox" id="jep-estado-correo"> Enviar al cliente el correo de ese estado, si lo tiene</label></div><table class="table"><tbody>';
    D.historial_estados.forEach(function (e) {
      h += '<tr><td>' + esc(e.nombre || 'Estado borrado') + '</td><td>' + esc(e.fecha) + '</td><td>' + esc(e.empleado || '') + '</td><td class="text-right">'
        + (D.historial_estados.length > 1 ? '<button type="button" class="btn btn-default btn-sm" data-a="borrar-estado" data-i="' + Number(e.id) + '" title="Quitar del historial"><i class="icon-trash"></i></button>' : '') + '</td></tr>';
    });
    return h + '</tbody></table>';
  }

  function pintarOtras() {
    return '<div class="row">' + etiqueta('Duplicar en un pedido nuevo', '<select class="form-control" id="jep-duplicar-estado">' + opcionesEstado(0, 'Elige su estado') + '</select>', 8)
      + etiqueta('&nbsp;', boton('duplicar', '<i class="icon-copy"></i> Duplicar', '', 'btn-default btn-block'), 4) + '</div>'
      + '<div class="checkbox"><label><input type="checkbox" id="jep-duplicar-stock" checked> Descontar el stock del pedido nuevo</label></div>'
      + '<p class="jep-ayuda">Copia productos, precios, descuentos, envío y direcciones. No copia pagos ni facturas y no manda correos.</p><hr>'
      + '<label>Enviar al cliente el resumen del pedido</label><textarea class="form-control" id="jep-mensaje-suelto" rows="2" placeholder="Mensaje (opcional)"></textarea><p style="margin-top:8px">' + boton('correo', '<i class="icon-envelope"></i> Enviar correo') + '</p>';
  }

  function pintarHistorial() {
    if (!D.historial.length) { return '<p>Todavía no se ha cambiado nada desde aquí.</p>'; }
    var h = '<table class="table"><tbody>';
    D.historial.forEach(function (l) {
      var a = Number(l.total_antes), b = Number(l.total_despues);
      h += '<tr' + (Number(l.deshecho) ? ' class="jep-borrada"' : '') + '><td style="white-space:nowrap">' + esc(fechaHora(l.date_add)) + '<br><span class="jep-ayuda">' + esc(l.empleado || '') + '</span></td><td class="jep-texto">' + esc(l.resumen)
        + (Math.abs(a - b) >= 0.005 ? '\nTotal: ' + dinero(a) + ' → ' + dinero(b) : '') + '</td><td class="text-right">'
        + (Number(l.puede) ? boton('deshacer', '<i class="icon-undo"></i> Deshacer', 'data-i="' + Number(l.id_log) + '"', 'btn-default btn-sm') : '') + '</td></tr>';
    });
    return h + '</tbody></table>';
  }

  /** Barra fija: totales, lista de cambios y botones. p = respuesta de «prever» o null */
  function pintarResumen(p, error) {
    var viejo = p ? p.viejo : { total: D.totales.total, total_te: D.totales.total_te };
    var nuevo = p ? p.nuevo : viejo;
    var pagado = p ? p.pagado : D.pagos.reduce(function (s, x) { return s + x.importe * x.factor; }, 0);
    var dif = red(nuevo.total - viejo.total, 2), pend = red(nuevo.total - pagado, 2);
    var h = '<tr><td>Total anterior</td><td>' + dinero(viejo.total) + '</td></tr><tr><td>Total nuevo</td><td><strong>' + dinero(nuevo.total) + '</strong></td></tr>'
      + '<tr><td>Sin impuestos</td><td>' + dinero(nuevo.total_te) + '</td></tr><tr class="jep-diferencia"><td>Diferencia</td><td><strong>' + (dif > 0 ? '+' : '') + dinero(dif) + '</strong></td></tr>'
      + '<tr><td>Pagado</td><td>' + dinero(pagado) + '</td></tr>'
      + (pend ? '<tr><td><strong>' + (pend > 0 ? 'Falta por cobrar' : 'Hay que devolver') + '</strong></td><td><strong>' + dinero(Math.abs(pend)) + '</strong></td></tr>' : '');
    $('#jep-totales').innerHTML = h;
    var t = '';
    if (error) {
      t = alerta('danger', error);
    } else if (p && p.cambios.length) {
      t = '<strong>Se va a guardar:</strong><ul id="jep-cambios">' + p.cambios.map(function (c) { return '<li>' + esc(c) + '</li>'; }).join('') + '</ul>';
      t += p.avisos.map(function (a) { return alerta('warning', a); }).join('');
    } else {
      t = '<p class="jep-ayuda">Sin cambios. Nada se guarda hasta que pulses «Guardar cambios».</p>';
    }
    $('#jep-plan').innerHTML = t;
    $('[data-a="guardar"]').disabled = !!error || !p || !p.cambios.length;
    $('[data-a="descartar"]').disabled = !tocado;
  }

  /* ------------------------------ Cambios en los campos ------------------------------ */

  function cambiado() {
    tocado = true;
    ++turno;
    $('[data-a="guardar"]').disabled = true;
    $('[data-a="descartar"]').disabled = false;
    clearTimeout(reloj);
    reloj = setTimeout(prever, 450);
  }
  function prever() {
    var mio = turno;
    pedir('prever', envio()).then(function (r) {
      if (mio === turno) {
        tocado = r.cambios.length > 0;
        pintarResumen(r);
      }
    }).catch(function (e) { if (mio === turno) { pintarResumen(null, e.message); } });
  }

  function poner(ruta, valor) {
    var p = ruta.split('.'), o = E;
    for (var i = 0; i < p.length - 1; i++) { o = o[p[i]]; }
    o[p[p.length - 1]] = valor;
    return o;
  }
  function escribir(ruta, valor) {
    var c = $('[data-c="' + ruta + '"]');
    if (c && c !== document.activeElement) { c.value = valor; }
  }

  function alCambiar(ev) {
    var c = ev.target, ruta = c.getAttribute && c.getAttribute('data-c');
    if (c.id === 'jep-stock' && tocado) { cambiado(); return; }
    if (c.id === 'jep-correo') { $('#jep-mensaje').style.display = c.checked ? '' : 'none'; return; }
    if (c.id === 'jep-numero' && ev.type === 'change') {
      $('#jep-fecha-factura').value = c.options[c.selectedIndex].getAttribute('data-fecha') || D.factura.ahora;
      return;
    }
    if (!ruta) { return; }
    // Los desplegables lanzan input y change: se atiende solo change. El texto, solo input.
    var cambio = c.tagName === 'SELECT' || c.type === 'checkbox';
    if (cambio !== (ev.type === 'change')) { return; }
    var valor = c.type === 'checkbox' ? (c.checked ? 1 : 0) : c.value;
    var o = poner(ruta, valor), p = ruta.split('.'), que = p[p.length - 1];

    if (p[0] === 'lineas') {
      if (que === 'base' || que === 'final' || que === 'dto') {
        o.precio = 1;
        if (que !== 'dto') { o.modo = que; } else if (o.modo === 'final') { o.modo = 'base'; }
      }
      if (que === 'base' || que === 'final' || que === 'dto' || que === 'iva') {
        calcularLinea(o);
        escribir('lineas.' + p[1] + '.base', campo(o.base, 4));
        escribir('lineas.' + p[1] + '.final', campo(o.final, 2));
      }
      $('[data-total="' + p[1] + '"]').innerHTML = totalLinea(o);
    } else if (p[0] === 'envio') {
      if (que === 'id_carrier') { o.id_carrier = Number(valor); }
      if (que === 'peso') { o.peso_tocado = 1; }
      if (que === 'te' || que === 'ti' || que === 'iva') {
        o.tocado = 1;
        if (que !== 'iva') { o.modo = que === 'ti' ? 'final' : 'base'; }
        var f = 1 + impuesto(o.iva).tasa / 100;
        if (o.modo === 'final') { o.te = red(num(o.ti) / f, 2); escribir('envio.te', campo(o.te, 2)); } else { o.ti = red(num(o.te) * f, 2); escribir('envio.ti', campo(o.ti, 2)); }
      }
    } else if (p[0] === 'envoltorio') {
      o.tocado = 1;
      var k = D.envoltorio.factor;
      if (que === 'te') { o.ti = red(num(o.te) * k, 2); escribir('envoltorio.ti', campo(o.ti, 2)); } else { o.te = red(num(o.ti) / k, 2); escribir('envoltorio.te', campo(o.te, 2)); }
    } else if (p[1] === 'dir_envio' || p[1] === 'dir_factura') {
      if (que === 'id') { o.id = Number(valor); o.editada = 0; o.campos = {}; pintarCliente(); }
      if (que === 'id_country') { o.id_state = 0; pintarCliente(); }
    }
    cambiado();
  }

  /* ------------------------------ Búsquedas ------------------------------ */

  function buscar(cual, op, texto, pinta) {
    var caja = $('#jep-lista-' + cual);
    clearTimeout(relojBusca);
    if (texto.trim().length < (/^\d+$/.test(texto.trim()) ? 1 : 2)) { caja.style.display = 'none'; return; }
    relojBusca = setTimeout(function () {
      pedir(op, { q: texto.trim() }).then(function (r) {
        var campoBusca = $('#jep-busca-' + cual);
        if (!campoBusca || campoBusca.value !== texto) { return; }
        caja.resultados = r.lista;
        caja.innerHTML = r.lista.length ? r.lista.map(function (x, i) { return '<a data-a="elegir-' + cual + '" data-i="' + i + '">' + pinta(x) + '</a>'; }).join('') : '<a>No hay resultados</a>';
        caja.style.display = '';
      }).catch(function (e) { caja.innerHTML = '<a>' + esc(e.message) + '</a>'; caja.style.display = ''; });
    }, 300);
  }

  /* ------------------------------ Botones ------------------------------ */

  function bloquear(si) {
    ocupado = si;
    cuerpo.style.opacity = si ? '.5' : '';
    cuerpo.style.pointerEvents = si ? 'none' : '';
  }
  /** Acción que repinta el pedido entero */
  function ejecutar(op, datos) {
    if (ocupado) { return; }
    bloquear(true);
    pedir(op, datos).then(function (r) {
      bloquear(false);
      empezar(r.datos);
      avisar('warning', r.avisos, r.hecho ? alerta('success', r.hecho) : '');
    }).catch(function (e) { bloquear(false); avisar('danger', [e.message]); });
  }
  /** Las acciones inmediatas no se mezclan con cambios a medias */
  function limpio() {
    if (!tocado) { return true; }
    avisar('warning', ['Tienes cambios sin guardar. Guárdalos o descártalos antes de hacer esto.']);
    return false;
  }

  var ACCIONES = {
    guardar: function () {
      var d = envio();
      d.correo = $('#jep-correo').checked ? 1 : 0;
      d.mensaje = $('#jep-mensaje').value;
      ejecutar('guardar', d);
    },
    descartar: function () {
      if (window.confirm('¿Descartar los cambios sin guardar?')) { avisar('info', []); ejecutar('cargar'); }
    },
    'quitar-linea': function (b) {
      var i = Number(b.getAttribute('data-i')), l = E.lineas[i];
      if (l.id) { E.borradas.push(l.id); } else { E.lineas.splice(i, 1); }
      pintarLineas();
      cambiado();
    },
    recuperar: function (b) {
      var l = E.lineas[Number(b.getAttribute('data-i'))];
      E.borradas = E.borradas.filter(function (x) { return x !== l.id; });
      pintarLineas();
      cambiado();
    },
    'elegir-producto': function (b) {
      var x = $('#jep-lista-producto').resultados[Number(b.getAttribute('data-i'))];
      $('#jep-lista-producto').style.display = 'none';
      $('#jep-busca-producto').value = '';
      pedir('producto', { id: x.id, id_attr: x.id_attr, nombre: x.nombre }).then(function (r) {
        anadirImpuesto(r.iva);
        r.linea.precio = 1;
        r.linea.modo = 'base';
        E.lineas.push(r.linea);
        pintarLineas();
        cambiado();
      }).catch(function (e) { avisar('danger', [e.message]); });
    },
    'elegir-cliente': function (b) {
      var x = $('#jep-lista-cliente').resultados[Number(b.getAttribute('data-i'))];
      pedir('direcciones', { id_cliente: x.id }).then(function (r) {
        var mismo = x.id === D.cliente.id;
        E.cliente = x;
        E.direcciones = mismo ? D.direcciones : r.lista;
        var primera = r.lista.length ? Number(r.lista[0].id) : 0;
        E.datos.dir_envio = { id: mismo ? D.dir_envio : primera, editada: 0, guardar: 0, campos: {} };
        E.datos.dir_factura = { id: mismo ? D.dir_factura : primera, editada: 0, guardar: 0, campos: {} };
        pintarCliente();
        cambiado();
      }).catch(function (e) { avisar('danger', [e.message]); });
    },
    porte: function () {
      pedir('porte', { id_carrier: E.envio.id_carrier }).then(function (r) {
        anadirImpuesto(r.porte.iva);
        E.envio.te = r.porte.te;
        E.envio.ti = r.porte.ti;
        E.envio.iva = r.porte.iva.clave;
        E.envio.modo = 'base';
        E.envio.tocado = 1;
        pintarEnvio();
        cambiado();
      }).catch(function (e) { avisar('danger', [e.message]); });
    },
    'mas-descuento': function () {
      E.descuentos.push({ id: 0, nombre: 'Descuento', valor: 0, tipo: 'e' });
      pintarDescuentos();
    },
    'quitar-descuento': function (b) {
      var d = E.descuentos.splice(Number(b.getAttribute('data-i')), 1)[0];
      if (d.id) { E.dto_borrados.push(d.id); }
      pintarDescuentos();
      cambiado();
    },
    'mas-pago': function () {
      E.pagos.push({ id: 0, importe: 0, metodo: D.forma_pago, trans: '', fecha: D.factura.ahora, moneda: '' });
      pintarPagos();
    },
    'quitar-pago': function (b) {
      var p = E.pagos.splice(Number(b.getAttribute('data-i')), 1)[0];
      if (p.id) { E.pagos_borrados.push(p.id); }
      pintarPagos();
      cambiado();
    },
    'editar-direccion': function (b) {
      var cual = b.getAttribute('data-i'), d = E.datos[cual], a = direccion(d.id);
      d.editada = d.editada ? 0 : 1;
      d.campos = {};
      if (d.editada) { CAMPOS.forEach(function (c) { d.campos[c[0]] = a[c[0]] === null ? '' : a[c[0]]; }); }
      pintarCliente();
      cambiado();
    },
    'borrar-documento': function (b) {
      if (!limpio()) { return; }
      var tipo = b.getAttribute('data-tipo');
      var t = '¿Borrar ' + b.getAttribute('data-nombre') + '?';
      if (tipo === 'factura') { t += '\n\nSu número quedará libre para otra factura. Si ya se la has mandado al cliente o a tu gestoría, lo correcto es hacer una rectificativa.'; }
      if (tipo === 'abono') { t += '\n\nLas unidades dejan de contar como devueltas. El stock no se mueve.'; }
      if (window.confirm(t)) { ejecutar('borrar_documento', { tipo: tipo, id: b.getAttribute('data-i') }); }
    },
    factura: function () {
      if (limpio()) { ejecutar('factura', { numero: $('#jep-numero').value, fecha: $('#jep-fecha-factura').value }); }
    },
    estado: function () {
      if (limpio()) { ejecutar('estado', { id: $('#jep-estado').value, correo: $('#jep-estado-correo').checked ? 1 : 0 }); }
    },
    'borrar-estado': function (b) {
      if (limpio() && window.confirm('¿Quitar este estado del historial?\n\nSi es el actual, el pedido vuelve al anterior. No se mueve stock ni se manda ningún correo.')) { ejecutar('borrar_estado', { id: b.getAttribute('data-i') }); }
    },
    deshacer: function (b) {
      if (limpio() && window.confirm('¿Deshacer este cambio y dejar el pedido como estaba antes?')) { ejecutar('deshacer', { id: b.getAttribute('data-i') }); }
    },
    duplicar: function () {
      if (!limpio() || ocupado) { return; }
      if ($('#jep-duplicar-estado').value === '0') { avisar('warning', ['Elige el estado del pedido nuevo.']); return; }
      if (!window.confirm('¿Crear un pedido nuevo igual que este?')) { return; }
      bloquear(true);
      pedir('duplicar', { estado: $('#jep-duplicar-estado').value, stock: $('#jep-duplicar-stock').checked ? 1 : 0 }).then(function (r) {
        bloquear(false);
        avisar('warning', r.avisos, '<div class="alert alert-success">Creado el pedido ' + Number(r.id) + '. <a href="' + esc(raiz.getAttribute('data-editar') + '&id_order=' + Number(r.id)) + '"><strong>Abrirlo</strong></a></div>');
      }).catch(function (e) { bloquear(false); avisar('danger', [e.message]); });
    },
    correo: function () {
      if (limpio() && window.confirm('¿Enviar el resumen del pedido a ' + D.cliente.email + '?')) { ejecutar('correo', { mensaje: $('#jep-mensaje-suelto').value }); }
    }
  };

  raiz.addEventListener('input', function (ev) {
    if (ev.target.id === 'jep-busca-producto') {
      buscar('producto', 'productos', ev.target.value, function (x) {
        return '<strong>' + esc(x.nombre) + '</strong><br><span class="jep-ayuda">' + esc(x.ref) + ' · stock ' + Number(x.stock) + (x.activo ? '' : ' · desactivado') + '</span>';
      });
      return;
    }
    if (ev.target.id === 'jep-busca-cliente') {
      buscar('cliente', 'clientes', ev.target.value, function (x) {
        return '<strong>' + esc(x.nombre) + '</strong>' + (x.empresa ? ' (' + esc(x.empresa) + ')' : '') + '<br><span class="jep-ayuda">' + esc(x.email) + ' · ' + Number(x.id) + '</span>';
      });
      return;
    }
    alCambiar(ev);
  });
  raiz.addEventListener('change', alCambiar);
  raiz.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-a]');
    if (b && !b.disabled && ACCIONES[b.getAttribute('data-a')]) { ACCIONES[b.getAttribute('data-a')](b); }
  });
  document.addEventListener('click', function (ev) {
    if (D && !ev.target.closest('.jep-busca')) {
      ['producto', 'cliente'].forEach(function (c) { var l = $('#jep-lista-' + c); if (l) { l.style.display = 'none'; } });
    }
  });
  window.addEventListener('beforeunload', function (ev) {
    if (tocado) { ev.preventDefault(); ev.returnValue = ''; }
  });

  pedir('cargar').then(function (r) { empezar(r.datos); }).catch(function (e) { cuerpo.innerHTML = alerta('danger', e.message); });
})();

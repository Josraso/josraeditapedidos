# Cambios

## 1.0.3 — 2026-12-23

- Los desplegables y campos del editor ya no salen con el texto cortado.
- La barra de totales ocupa menos alto.

## 1.0.2 — 2026-12-23

- Corregido el error de base de datos «BIGINT UNSIGNED value is out of range» al abrir un pedido en tiendas con pocas ventas.

## 1.0.1 — 2026-12-23

- Al pulsar «Modificar» o una fila del listado se abre el editor del módulo. En PrestaShop 1.7.7 y posteriores (también 8 y 9) llevaba a la ficha original del pedido.

## 1.0.0 — 2026-12-23

- Botón «Editar pedidos» en la barra superior que abre una pantalla propia con el listado y el editor. La lista y la ficha de pedidos de PrestaShop no se tocan.
- Buscador por número de pedido o factura, referencia, cliente, correo, empresa y producto, con filtros por estado y fecha.
- Edición de productos (nombre, referencias, peso, cantidad, precio con o sin impuestos, descuento e IVA con recargo), añadir y quitar productos con ajuste de stock.
- Edición de transportista, coste, seguimiento, peso, envoltorio, descuentos, pagos, fecha, referencia, forma de pago, cliente, direcciones y nota interna.
- Antes de guardar se ve el total anterior, el nuevo, la diferencia y lo que falta por cobrar o hay que devolver.
- Los pedidos con factura se pueden editar: la factura se recalcula y conserva su número y su fecha.
- Borrar facturas, albaranes y abonos. El número de una factura borrada queda libre para volver a usarlo, a mano o de forma automática.
- Historial de cambios por pedido, con quién lo hizo, y opción de deshacer el último.
- Cambiar el estado con o sin correo y quitar estados del historial.
- Duplicar un pedido en otro nuevo.
- Correo opcional al cliente con el pedido actualizado.
- Aviso cuando el pedido ya tiene albarán en FacturaScripts.

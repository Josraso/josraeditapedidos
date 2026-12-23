<div class="panel">
  <div class="panel-heading"><i class="icon-pencil"></i> Editar pedidos</div>
  <p><a href="{$jep_url|escape:'html':'UTF-8'}" class="btn btn-primary"><i class="icon-list"></i> Abrir la pantalla de pedidos</a></p>
  <p>También se abre con el botón <strong>Editar pedidos</strong> de la barra superior, desde cualquier página del panel.</p>
  <ul>
    <li>Nada se guarda hasta pulsar <strong>Guardar cambios</strong>. Antes se ve el total anterior, el nuevo y la diferencia.</li>
    <li>Si el pedido tiene factura, se recalcula y conserva su número y su fecha.</li>
    <li>Al borrar una factura, su número queda libre. El último número lo vuelve a usar PrestaShop solo; los intermedios se eligen al generar una factura desde el editor o se reparten solos con el ajuste de abajo.</li>
    <li>Cada cambio queda en el historial del pedido, con quién lo hizo, y el último se puede deshacer.</li>
    <li>Los permisos de cada perfil se dan en Parámetros avanzados &gt; Equipo &gt; Permisos, en «Editar pedidos».</li>
  </ul>
</div>
<div class="panel">
  <div class="panel-heading"><i class="icon-file-text"></i> Números de factura libres</div>
  {if $jep_libres}
    <table class="table">
      <thead><tr><th>Número</th><th>Fecha que tenía</th><th>Pedido</th></tr></thead>
      <tbody>
        {foreach from=$jep_libres item=l}
          <tr><td><strong>{$l.numero|intval}</strong></td><td>{$l.fecha|escape:'html':'UTF-8'}</td><td>{$l.id_order|intval}</td></tr>
        {/foreach}
      </tbody>
    </table>
  {else}
    <p>No hay ninguno. Aparecerán aquí los de las facturas que borres.</p>
  {/if}
</div>

{* Botón «Editar pedidos» de la barra superior *}
<div id="jep-boton" class="component" style="float:left;padding:0 10px;white-space:nowrap">
  <a href="{$jep_url|escape:'html':'UTF-8'}" class="btn btn-link btn-sm" title="Editar pedidos" style="display:inline-block;line-height:28px;padding:0 8px;color:inherit">
    &#9998; Editar pedidos
  </a>
</div>
<script>
(function () {
  var b = document.getElementById('jep-boton'), q = document.getElementById('quick_select');
  var c = q && q.closest ? q.closest('#header_quick, #quick-access-container, .component') : null;
  if (b && c && c.parentNode) { c.parentNode.insertBefore(b, c.nextSibling); }
})();
</script>

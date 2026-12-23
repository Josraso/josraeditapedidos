<div class="panel">
  <form method="post" action="{$jep_url|escape:'html':'UTF-8'}">
    <input type="hidden" name="jep_buscar" value="1">
    <div class="row">
      <div class="col-lg-6 col-md-8">
        <div class="input-group">
          <input type="text" class="form-control" name="jep_q" value="{$jep_q|escape:'html':'UTF-8'}" maxlength="100" autofocus
            placeholder="Número de pedido o factura, referencia, cliente, correo, empresa o producto">
          <span class="input-group-btn">
            <button type="submit" class="btn btn-primary"><i class="icon-search"></i> Buscar</button>
          </span>
        </div>
      </div>
      {if $jep_q !== ''}
        <div class="col-lg-6 col-md-4">
          <button type="submit" class="btn btn-default" onclick="this.form.jep_q.value='';"><i class="icon-remove"></i> Quitar búsqueda</button>
        </div>
      {/if}
    </div>
  </form>
</div>

{* Shared VideoJS synchronization options form fields (used by admin_sync.tpl and admin_photo.tpl) *}
{if !isset($vjs_wrap_fieldsets) or $vjs_wrap_fieldsets}<fieldset id="syncmeta">{/if}
  {if !isset($vjs_show_meta_legend) or $vjs_show_meta_legend}<legend>{'SYNC_METADATA'|@translate}</legend>{/if}
  <ul>
    <li>
      <strong>{'SYNC_REQUIRE'|@translate}</strong>
    </li>
    <li>
      <label><input type="checkbox" name="{$vjs_prefix|default:''|escape:'html'}metadata" value="1" {if $metadata}checked="checked"{/if}/> {'Synchronize metadata'|@translate}</label>
      <a class="icon-info-circled-1" title="{'SYNC_METADATA_DESC'|@translate|escape:'html'}"></a>
    </li>
  </ul>
{if !isset($vjs_wrap_fieldsets) or $vjs_wrap_fieldsets}</fieldset>{/if}

{if !isset($vjs_wrap_fieldsets) or $vjs_wrap_fieldsets}<fieldset id="syncposter">{/if}
  <legend>{'SYNC_POSTER_TITLE'|@translate}</legend>
  <ul>
    <li>
      <label><input type="checkbox" name="{$vjs_prefix|default:''|escape:'html'}representative" value="1" {if $representative}checked="checked"{/if}/> <span class="property">{'SYNC_REPRESENTATIVES'|@translate}</span></label>
      <a class="icon-info-circled-1" title="{'SYNC_REPRESENTATIVES_DESC'|@translate|escape:'html'}"></a>
    </li>
    <li>
      <strong>{'SYNC_POSTER_REQUIRE'|@translate}</strong>
    </li>
    <li>
      <label><input type="checkbox" name="{$vjs_prefix|default:''|escape:'html'}poster" value="1" data-vjs-toggle-target="poster" {if $poster}checked="checked"{/if}/> {'SYNC_POSTER'|@translate}</label>
      <span data-vjs-toggle-group="poster"><input type="text" name="{$vjs_prefix|default:''|escape:'html'}postersec" value="{$postersec|escape:'html'}" size="2"/></span>
      <a class="icon-info-circled-1" title="{'SYNC_POSTER_DESC'|@translate|escape:'html'}"></a>
    </li>
    <li data-vjs-toggle-group="poster">
      <label><input type="checkbox" name="{$vjs_prefix|default:''|escape:'html'}posteroverwrite" value="1" {if $posteroverwrite}checked="checked"{/if}/> {'SYNC_POSTEROVERWRITE'|@translate}</label>
      <a class="icon-info-circled-1" title="{'SYNC_POSTEROVERWRITE_DESC'|@translate|escape:'html'}"></a>
    </li>
    <li data-vjs-toggle-group="poster">
      <label><span class="property">{'SYNC_OUTPUT'|@translate}</span></label>
      <label><input type="radio" name="{$vjs_prefix|default:''|escape:'html'}output" value="jpg" {if !isset($output) or $output != "png"}checked="checked"{/if}/> JPG</label>
      <label><input type="radio" name="{$vjs_prefix|default:''|escape:'html'}output" value="png" {if isset($output) and $output == "png"}checked="checked"{/if}/> PNG</label>
      <a class="icon-info-circled-1" title="{'SYNC_OUTPUT_DESC'|@translate|escape:'html'}"></a>
    </li>
    <li data-vjs-toggle-group="poster">
      <label><input type="checkbox" name="{$vjs_prefix|default:''|escape:'html'}posteroverlay" value="1" {if $posteroverlay}checked="checked"{/if}/> {'SYNC_POSTEROVERLAY'|@translate}</label>
      <a class="icon-info-circled-1" title="{'SYNC_POSTEROVERLAY_DESC'|@translate|escape:'html'}"></a>
      {if isset($vjs_show_overlay_preview) and $vjs_show_overlay_preview}
      <a class="showInfo" title="<img src='{$VIDEOJS_PATH|escape:'html'}admin/example-frame.jpg'>">i</a>
      {/if}
    </li>
  </ul>
{if !isset($vjs_wrap_fieldsets) or $vjs_wrap_fieldsets}</fieldset>{/if}

{if !isset($vjs_wrap_fieldsets) or $vjs_wrap_fieldsets}<fieldset id="syncthumb">{/if}
  <legend>{'SYNC_THUMB'|@translate}</legend>
  <ul>
    <li>
      <strong>{'SYNC_POSTER_REQUIRE'|@translate}</strong>
    </li>
    <li>
      <label><input type="checkbox" name="{$vjs_prefix|default:''|escape:'html'}thumb" value="1" data-vjs-toggle-target="thumb" {if $thumb}checked="checked"{/if}/> {'SYNC_THUMBSEC'|@translate}</label>
      <span data-vjs-toggle-group="thumb">
      {if !isset($vjs_use_range) or $vjs_use_range}
        <input class="range-input" type="range" id="{$vjs_prefix|default:''|escape:'html'}thumbsec" name="{$vjs_prefix|default:''|escape:'html'}thumbsec" value="{$thumbsec|escape:'html'}" min="1" max="60" step="1"/>
        <output name="thumbsecValue" for="{$vjs_prefix|default:''|escape:'html'}thumbsec">{$thumbsec|escape:'html'}</output>
      {else}
        <input type="text" name="{$vjs_prefix|default:''|escape:'html'}thumbsec" value="{$thumbsec|escape:'html'}" size="2"/>
      {/if}
      </span>
      <a class="icon-info-circled-1" title="{'SYNC_THUMBSEC_DESC'|@translate|escape:'html'}"></a>
    </li>
    <li data-vjs-toggle-group="thumb">
      <label><input type="checkbox" name="{$vjs_prefix|default:''|escape:'html'}thumboverwrite" value="1" {if isset($thumboverwrite) and $thumboverwrite}checked="checked"{/if}/> {'SYNC_THUMBOVERWRITE'|@translate}</label>
      <a class="icon-info-circled-1" title="{'SYNC_THUMBOVERWRITE_DESC'|@translate|escape:'html'}"></a>
    </li>
    <li data-vjs-toggle-group="thumb">
      <label>{'SYNC_THUMBSIZE'|@translate}</label>
      <input type="text" name="{$vjs_prefix|default:''|escape:'html'}thumbsize" value="{$thumbsize|escape:'html'}" size="6" placeholder="120x68"/>
      <a class="icon-info-circled-1" title="{'SYNC_THUMBSIZE_DESC'|@translate|escape:'html'}"></a>
    </li>
  </ul>
{if !isset($vjs_wrap_fieldsets) or $vjs_wrap_fieldsets}</fieldset>{/if}

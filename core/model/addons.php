<?php
/**
 * @deprecated 兼容壳 — 转发到 \App\Service\System\AddonService
 */
function _include($srcfile)
{
    return \App\Service\System\AddonService::includeFile($srcfile);
}

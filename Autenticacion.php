
<?php

function coincideRol(string $tipoLogin, string $rolUsuario): bool
{
    return strtolower(trim($tipoLogin)) ===
           strtolower(trim($rolUsuario));
}

<?php

if (function_exists("curl_init")) {
    echo "cURL está funcionando!";
} else {
    echo "cURL NÃO está habilitado!";
}

?>
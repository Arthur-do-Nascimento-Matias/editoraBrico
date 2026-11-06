<?php

return [
    'site_url' => rtrim((string) (getenv('BRICO_SITE_URL') ?: 'http://localhost:8000'), '/'),
    'envios_por_execucao' => 20,
    'max_tentativas' => 5,
];
<?php

declare(strict_types=1);

return [
    'encryption_key_not_provisioned'   => 'No hay ninguna clave de cifrado configurada. Ejecuta `php spark env:provision` antes de continuar.',
    'no_permission_module'             => 'No tienes permiso para accesar el módulo llamado',
    'throttle_key_not_provisioned'     => 'No hay ninguna clave de limitación configurada. Ejecuta `php spark env:provision` antes de continuar.',
    'unable_to_create_env_file'        => 'No se pudo crear {filePath} para aprovisionar throttle.key',
    'unable_to_lock_file'              => 'No se pudo bloquear {filePath}: {reason}',
    'unable_to_open_lock_file'         => 'No se pudo abrir {filePath}: {reason}',
    'unable_to_persist_encryption_key' => 'No se pudo guardar la clave de cifrado en {filePath}',
    'unable_to_persist_throttle_key'   => 'No se pudo guardar throttle.key en {filePath}',
    'unable_to_read_env_file'          => 'No se pudo leer {filePath} para aprovisionar throttle.key',
    'unknown'                          => 'Error inesperado',
];

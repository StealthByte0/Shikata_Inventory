<?php
// Shikata: inventario multicuenta (VMware + Ansible). Sin datos de ningún cliente aquí: todo se captura en la app.
return [
    'app_nombre' => 'Shikata',
    'db_path'    => getenv('ATALAYA_DB') ?: __DIR__ . '/../storage/atalaya.db',
    'storage'    => __DIR__ . '/../storage',
    'python'     => __DIR__ . '/../.venv/bin/python',       // si no existe se usa python3 del sistema
    'ansible_playbook' => __DIR__ . '/../.venv/bin/ansible-playbook',
    'gcloud'     => (getenv('HOME') ?: '/root') . '/google-cloud-sdk/bin/gcloud',   // si no existe se busca «gcloud» en el PATH
    'gcloud_ca'  => null,   // CAs para gcloud (proxy con inspección SSL): null = almacén del sistema si existe; '' = el propio de gcloud; o la ruta de un .pem
    'forks'      => 25,
    'timeout_ssh' => 15,
];

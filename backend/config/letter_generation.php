<?php

return [
    'libreoffice_path' => env('SLPA_LIBREOFFICE_PATH'),
    'conversion_timeout' => 120,
    'conversion_work_root' => env('SLPA_LO_WORK_ROOT', PHP_OS_FAMILY === 'Windows' ? (getenv('SystemDrive') ?: 'C:').'/slpa-lo-work' : sys_get_temp_dir().'/slpa-lo-work'),
    'conversion_profile_root' => env('SLPA_LO_PROFILE_ROOT', PHP_OS_FAMILY === 'Windows' ? (getenv('SystemDrive') ?: 'C:').'/slpa-lo-profile' : sys_get_temp_dir().'/slpa-lo-profile'),
];

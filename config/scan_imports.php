<?php

return [
    'token' => env('SCAN_IMPORT_TOKEN', ''),
    'folder' => env('SCAN_FOLDER_PATH'),
    'pdf_renderer' => env('SCAN_FOLDER_PDF_RENDERER', 'pdftoppm'),
    'zxing_library' => env('SCAN_FOLDER_ZXING_LIBRARY'),
];

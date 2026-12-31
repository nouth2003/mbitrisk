<?php
require_once __DIR__ . '/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\IOFactory;

try {
    $spreadsheet = IOFactory::load(__DIR__ . '/code-mbrisk/governance/Risks_Import_Template.xlsx');
    $worksheet = $spreadsheet->getActiveSheet();
    $header = $worksheet->toArray()[0];
    
    echo "Template Headers:\n";
    echo "================\n";
    foreach ($header as $col => $value) {
        if ($value !== null && $value !== '') {
            echo 'Column ' . ($col + 1) . ': "' . $value . '"' . "\n";
        }
    }
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}

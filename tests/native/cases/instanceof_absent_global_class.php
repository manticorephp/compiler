<?php
function norm(\Throwable $e): array {
    $data = ['m' => $e->getMessage()];
    if ($e instanceof \SoapFault) {
        if (isset($e->faultcode)) { $data['faultcode'] = $e->faultcode; }
        if (isset($e->faultactor)) { $data['faultactor'] = $e->faultactor; }
        if (isset($e->detail)) { $data['detail'] = $e->detail; }
    }
    return $data;
}
echo json_encode(norm(new RuntimeException('x'))), "\n";

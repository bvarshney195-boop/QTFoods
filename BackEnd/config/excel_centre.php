<?php

return [
    'enabled' => (bool) env('EXCEL_CENTRE_ENABLED', false),
    'max_upload_kilobytes' => (int) env('EXCEL_CENTRE_MAX_UPLOAD_KB', 10240),
    'max_rows' => (int) env('EXCEL_CENTRE_MAX_ROWS', 10000),
];

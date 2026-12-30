<?php

return [
    'temporary_file_upload' => [
        // Includes encrypted PFX uploads. Never use a public/remote default disk for temporary originals.
        'disk' => 'private-uploads',
        'directory' => 'livewire-tmp',
        'rules' => ['required', 'file', 'max:12288'],
        'middleware' => 'throttle:60,1',
        // Preserve normal image/media previews; PFX/P12 must never be previewable.
        'preview_mimes' => [
            'png', 'gif', 'bmp', 'svg', 'wav', 'mp4', 'mov', 'avi', 'wmv',
            'mp3', 'm4a', 'jpg', 'jpeg', 'mpga', 'webp', 'wma',
        ],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],
];

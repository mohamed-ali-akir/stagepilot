<?php

/*
 * Only the Livewire settings StagePilot changes; every other key keeps the default of the package.
 */
return [

    /*
     * Livewire stores each upload in a temporary folder (storage/app/private/livewire-tmp) as soon as the file is
     * chosen, before the questionnaire validates it. Its defaults accept any file up to 12 MB, 60 times a minute.
     * The only upload of the application is the CV: the same rules as the questionnaire apply from the first byte,
     * so nobody can fill the disk of the server with other files.
     */
    'temporary_file_upload' => [
        'disk' => env('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK'),
        'rules' => ['required', 'file', 'mimes:pdf', 'max:5120'],
        'directory' => null,
        'middleware' => 'throttle:10,1',
        'preview_mimes' => [],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],

];

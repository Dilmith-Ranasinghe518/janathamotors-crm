<?php

use Illuminate\Support\Facades\Route;

// Every page that isn't the API is the React app (resources/js), rendered by resources/views/app.blade.php.
Route::view('/{any?}', 'app')->where('any', '^(?!api|up|sanctum|storage|build).*$');

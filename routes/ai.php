<?php

use App\Http\Middleware\AuthenticateMcpBearer;
use App\Mcp\Servers\SplitlineServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;

if (config('splitline_mcp.enabled')) {
    Mcp::local('splitline', SplitlineServer::class);
}

Route::middleware(['throttle:mcp', AddWwwAuthenticateHeader::class, AuthenticateMcpBearer::class])->group(static function (): void {
    Mcp::web('/mcp', SplitlineServer::class);
});

<?php

namespace App\Mcp\Concerns;

use App\Support\McpSettings;

trait ChecksMcpEnabled
{
    public function shouldRegister(): bool
    {
        return app(McpSettings::class)->isEnabled();
    }
}

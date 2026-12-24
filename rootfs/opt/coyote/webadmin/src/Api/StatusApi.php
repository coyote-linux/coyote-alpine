<?php

namespace Coyote\WebAdmin\Api;

class StatusApi extends BaseApi
{
    public function index(array $params = []): void
    {
        $this->json(['status' => 'ok']);
    }

    public function system(array $params = []): void
    {
        $this->json([
            'hostname' => gethostname(),
            'version' => COYOTE_VERSION,
            'uptime' => (int)@file_get_contents('/proc/uptime'),
        ]);
    }

    public function disabled(array $params = []): void
    {
        $this->error('API endpoint disabled', 410);
    }
}

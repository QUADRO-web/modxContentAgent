<?php

namespace ContentAgent\Tools;

use ContentAgent\Service;

class GetSiteInfo extends Tool
{
    public function name(): string
    {
        return 'get_site_info';
    }

    public function title(): string
    {
        return 'Website und Rechte';
    }

    public function description(): string
    {
        return 'Zeigt, mit welcher Website und welchem Benutzer der Agent verbunden ist, welche Kontexte es gibt und was der Benutzer darf.';
    }

    public function run(array $input): array
    {
        $modx = $this->service->modx;
        $may = static fn (string ...$permissions) => !in_array(false, array_map(static fn (string $p) => (bool) $modx->hasPermission($p), $permissions), true);
        $contexts = [];
        foreach ($this->service->resources()->contexts() as $key => $name) {
            $contexts[] = ['key' => $key, 'name' => $name];
        }

        return [
            'site_name' => (string) $modx->getOption('site_name'),
            'site_url' => (string) $modx->getOption('site_url'),
            'user' => (string) $modx->user->get('username'),
            'contexts' => $contexts,
            'permissions' => [
                'create' => $may('new_document', 'save_document'),
                'edit' => $may('edit_document', 'save_document'),
                'publish' => $may('publish_document'),
                'unpublish' => $may('unpublish_document'),
                'list_media' => $may('file_list'),
                'upload' => $may('file_upload'),
            ],
            'contentblocks' => $this->service->contentBlocks() !== null,
            'version' => Service::VERSION,
        ];
    }
}

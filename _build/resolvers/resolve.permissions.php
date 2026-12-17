<?php
/**
 * ContentAgent – Berechtigungen
 *
 * Vorlage „ContentAgentTemplate“ mit contentagent_use (eigene Verbindungen) und contentagent_manage (alle), dazu
 * die Richtlinien „ContentAgent“ (nur use, für Redaktionen) und „ContentAgent Admin“ (beide). Bei der
 * Erstinstallation bekommt nur die Gruppe „Administrator“ Zugriff, weitere Gruppen schaltet ein Admin frei.
 *
 * @var object $object
 * @var array $options
 */

use MODX\Revolution\modAccessContext;
use MODX\Revolution\modAccessPermission;
use MODX\Revolution\modAccessPolicy;
use MODX\Revolution\modAccessPolicyTemplate;
use MODX\Revolution\modUserGroup;
use MODX\Revolution\modX;
use xPDO\Transport\xPDOTransport;

if (!$object->xpdo) {
    return true;
}
/** @var modX $modx */
$modx = $object->xpdo;
$policies = [
    'ContentAgent' => ['contentagent.policy_desc', ['contentagent_use' => true, 'contentagent_manage' => false]],
    'ContentAgent Admin' => ['contentagent.policy_admin_desc', ['contentagent_use' => true, 'contentagent_manage' => true]],
];
$template = $modx->getObject(modAccessPolicyTemplate::class, ['name' => 'ContentAgentTemplate']);

if ($options[xPDOTransport::PACKAGE_ACTION] === xPDOTransport::ACTION_UNINSTALL) {
    foreach (array_keys($policies) as $name) {
        if ($policy = $modx->getObject(modAccessPolicy::class, ['name' => $name])) {
            $modx->removeCollection(modAccessContext::class, ['policy' => $policy->get('id')]);
            $policy->remove();
        }
    }
    if ($template) {
        $modx->removeCollection(modAccessPermission::class, ['template' => $template->get('id')]);
        $template->remove();
    }
    $modx->getCacheManager()->flushPermissions();

    return true;
}

if (!$template) {
    $template = $modx->newObject(modAccessPolicyTemplate::class);
    $template->fromArray(['name' => 'ContentAgentTemplate', 'template_group' => 1, 'description' => 'contentagent.policy_template_desc', 'lexicon' => 'contentagent:permissions']);
    if (!$template->save()) {
        $modx->log(modX::LOG_LEVEL_ERROR, '[ContentAgent] Could not create the policy template.');

        return false;
    }
}
foreach (['use', 'manage'] as $name) {
    $key = ['template' => $template->get('id'), 'name' => 'contentagent_' . $name];
    if (!$modx->getCount(modAccessPermission::class, $key)) {
        $permission = $modx->newObject(modAccessPermission::class);
        $permission->fromArray($key + ['description' => 'contentagent.permission_' . $name . '_desc', 'value' => true]);
        $permission->save();
    }
}
foreach ($policies as $name => [$description, $data]) {
    $policy = $modx->getObject(modAccessPolicy::class, ['name' => $name]);
    if ($policy) {
        continue; // eigene Anpassungen bleiben bei einem Update erhalten
    }
    $policy = $modx->newObject(modAccessPolicy::class);
    $policy->fromArray(['name' => $name, 'description' => $description, 'parent' => 0, 'class' => '', 'lexicon' => 'contentagent:permissions', 'template' => $template->get('id')]);
    $policy->set('data', $data);
    $policy->save();
    $group = $name === 'ContentAgent Admin' ? $modx->getObject(modUserGroup::class, ['name' => 'Administrator']) : null;
    if ($group) {
        $access = $modx->newObject(modAccessContext::class);
        $access->fromArray(['target' => 'mgr', 'principal_class' => modUserGroup::class, 'principal' => $group->get('id'), 'policy' => $policy->get('id'), 'authority' => 9999]);
        $access->save();
    }
}
$modx->getCacheManager()->flushPermissions();
$modx->getCacheManager()->refresh(['lexicon_topics' => []]);

return true;

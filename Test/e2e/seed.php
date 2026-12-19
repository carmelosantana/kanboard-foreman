<?php
// Run by mcp.sh inside the throwaway container. Prints tokens as JSON.
require '/var/www/app/app/common.php';
$member = $container['userModel']->create(['username' => 'member', 'password' => bin2hex(random_bytes(8))]);
$container['configModel']->save(['application_url' => getenv('ORIGIN')]);
$tokens = new Kanboard\Plugin\McpServer\Auth\TokenStore($container['db']);
$issue = static fn (string $username, int $id, string $scope): string => $username.':'.$tokens->issue($id, 'live', $scope, null)['token'];
echo json_encode([
    'admin' => $issue('admin', 1, 'write'),
    'reader' => $issue('admin', 1, 'read'),
    'user' => $issue('member', $member, 'write'),
]);

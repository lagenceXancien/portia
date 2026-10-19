<?php
declare(strict_types=1);
namespace AgentWork\Application;
interface MissionGatewayTokenInterface { public function token(array $mission): string; }

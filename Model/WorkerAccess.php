<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Acl\BuilderFactory;
use Magento\Framework\Authorization\Policy\AclFactory;
use Magento\User\Model\ResourceModel\User;
use Magento\User\Model\UserFactory;

/**
 * Resolve the worker's approval against the current account and role.
 */
class WorkerAccess
{
    /**
     * @param UserFactory $users
     * @param User $resource
     * @param BuilderFactory $builders
     * @param AclFactory $policies
     */
    public function __construct(
        private readonly UserFactory $users,
        private readonly User $resource,
        private readonly BuilderFactory $builders,
        private readonly AclFactory $policies
    ) {
    }

    /**
     * Check an explicit set of permissions against the current role.
     *
     * @param int $actor
     * @param array $rights
     */
    public function hasRights(int $actor, array $rights): bool
    {
        if ($actor < 1 || !$rights) {
            return false;
        }
        $user = $this->users->create();
        $this->resource->load($user, $actor);
        if (!$user->getId() || !$user->getIsActive() || !$user->getAclRole()) {
            return false;
        }
        // Magento can populate the runtime ACL for a single role. Keep it local to this decision.
        $builder = $this->builders->create();
        $policy = $this->policies->create(['aclBuilder' => $builder]);
        $role = (string)$user->getAclRole();
        foreach ($rights as $resource) {
            if (!$policy->isAllowed($role, $resource) || !$builder->getAcl()->hasResource($resource)) {
                return false;
            }
        }
        return true;
    }
}

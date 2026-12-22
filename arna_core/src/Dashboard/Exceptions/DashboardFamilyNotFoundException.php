<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Dashboard\Exceptions;
use MaaleArna\Arna\Core\Exceptions\CoreException;
final class DashboardFamilyNotFoundException extends CoreException {
    public function __construct() {
        parent::__construct('The requested dashboard family is not available.', 'DASHBOARD_FAMILY_NOT_FOUND');
        $this->setHttpStatusCode(404);
    }
}
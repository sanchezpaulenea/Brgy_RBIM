import { createRouter, createWebHistory } from 'vue-router';
import { useAuth } from '@/composables/useAuth';

const routes = [
    {
        path: '/',
        redirect: '/login',
    },
    {
        path: '/login',
        name: 'login',
        component: () => import('@/pages/auth/LoginPage.vue'),
        meta: { guestOnly: true },
    },
    {
        path: '/change-password',
        name: 'change-password',
        component: () => import('@/pages/auth/ChangePasswordPage.vue'),
        meta: { requiresAuth: true, allowWhileMustChangePassword: true },
    },
    {
        path: '/dashboard',
        name: 'dashboard',
        component: () => import('@/pages/DashboardPage.vue'),
        meta: { requiresAuth: true, title: 'Dashboard' },
    },
    {
        path: '/dashboard/category/:chartKey',
        name: 'dashboard-category',
        component: () => import('@/pages/dashboard/CategoryChartPage.vue'),
        meta: { requiresAuth: true, title: 'Statistic' },
    },
    {
        path: '/dashboard/:statId',
        name: 'dashboard-statistic',
        component: () => import('@/pages/dashboard/StatisticPage.vue'),
        meta: { requiresAuth: true, title: 'Statistic' },
    },
    {
        path: '/personnel',
        name: 'personnel',
        component: () => import('@/pages/personnel/PersonnelPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['personnel.view', 'personnel.create', 'personnel.update'],
        },
    },
    {
        path: '/personnel/positions',
        name: 'personnel-positions',
        component: () => import('@/pages/personnel/PersonnelPositionsPage.vue'),
        meta: {
            requiresAuth: true,
            requiresSuperAdmin: true,
            requiresPermissions: ['pposition.view'],
        },
    },
    {
        path: '/users',
        name: 'users',
        component: () => import('@/pages/users/UsersPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['user.view'],
        },
    },
    {
        path: '/users/roles',
        name: 'user-roles',
        component: () => import('@/pages/users/UserRolesPage.vue'),
        meta: {
            requiresAuth: true,
            requiresSuperAdmin: true,
            requiresPermissions: ['userrole.view'],
        },
    },
    {
        path: '/users/role-permissions',
        name: 'role-permissions',
        component: () => import('@/pages/users/RolePermissionsPage.vue'),
        meta: {
            requiresAuth: true,
            requiresSuperAdmin: true,
            requiresPermissions: ['userrole.view'],
        },
    },
    {
        path: '/settings',
        name: 'settings',
        component: () => import('@/pages/settings/SettingsPage.vue'),
        meta: {
            requiresAuth: true,
            requiresSystemAdministrator: true,
            requiresPermissions: ['setting.view'],
        },
    },
    {
        path: '/households',
        name: 'households',
        component: () => import('@/pages/households/HouseholdsPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['household.view'],
        },
    },
    {
        path: '/households/register',
        name: 'household-register',
        component: () => import('@/pages/households/HouseholdRegisterPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['household.create'],
        },
    },
    {
        path: '/households/encode',
        name: 'household-encoding',
        redirect: { name: 'household-register' },
        meta: {
            requiresAuth: true,
        },
    },
    {
        path: '/households/streets',
        name: 'streets',
        component: () => import('@/pages/lookups/LookupManagementPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['street.view'],
            lookupKey: 'street',
        },
    },
    {
        path: '/households/pet-census',
        name: 'household-pet-census',
        component: () => import('@/pages/households/HouseholdPetCensusPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['petcensus.view'],
        },
    },
    {
        path: '/households/:id(\\d+)',
        name: 'household-detail',
        component: () => import('@/pages/households/HouseholdDetailPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['household.view'],
        },
    },
    {
        path: '/pet-census',
        redirect: { name: 'household-pet-census' },
    },
    {
        path: '/residents',
        name: 'residents',
        component: () => import('@/pages/residents/ResidentsPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['resident.view'],
        },
    },
    {
        path: '/flags',
        name: 'flags',
        component: () => import('@/pages/FlagsPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['resident.view'],
            title: 'Flags',
        },
    },
    {
        path: '/residents/verification',
        redirect: { name: 'residents' },
    },
    {
        path: '/residents/register',
        name: 'resident-register',
        component: () => import('@/pages/residents/ResidentRegisterPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['resident.create'],
        },
    },
    {
        path: '/residents/:id(\\d+)',
        name: 'resident-detail',
        component: () => import('@/pages/residents/ResidentDetailPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['resident.view'],
        },
    },
    {
        path: '/reports',
        name: 'reports',
        component: () => import('@/pages/reports/ReportGenerationPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['report.view'],
        },
    },
    {
        path: '/certificates',
        name: 'certificates',
        component: () => import('@/pages/certificates/CertificatesPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['certificate.view'],
        },
    },
    {
        path: '/certificates/history',
        name: 'certificate-history',
        component: () => import('@/pages/certificates/CertificateHistoryPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['certificate.view'],
        },
    },
    {
        path: '/certificates/history/:residentId',
        name: 'certificate-history-detail',
        component: () => import('@/pages/certificates/CertificateHistoryDetailPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['certificate.view'],
        },
    },
    {
        path: '/residents/nationalities',
        name: 'nationalities',
        component: () => import('@/pages/lookups/LookupManagementPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['nationality.view'],
            lookupKey: 'nationality',
        },
    },
    {
        path: '/residents/ethnicities',
        name: 'ethnicities',
        component: () => import('@/pages/lookups/LookupManagementPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['ethnicity.view'],
            lookupKey: 'ethnicity',
        },
    },
    {
        path: '/residents/religions',
        name: 'religions',
        component: () => import('@/pages/lookups/LookupManagementPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['religion.view'],
            lookupKey: 'religion',
        },
    },
    {
        path: '/settings/lookups/personnel-positions',
        redirect: { name: 'personnel-positions' },
    },
    {
        path: '/settings/lookups/user-roles',
        redirect: { name: 'user-roles' },
    },
    {
        path: '/settings/lookups/role-permissions',
        redirect: { name: 'role-permissions' },
    },
    {
        path: '/settings/audit-logs',
        name: 'audit-logs',
        component: () => import('@/pages/logs/LogsPage.vue'),
        meta: {
            requiresAuth: true,
            requiresSystemAdministrator: true,
            requiresPermissions: ['auditlog.view'],
            logType: 'audit',
        },
    },
    {
        path: '/settings/user-logs',
        name: 'user-logs',
        component: () => import('@/pages/logs/LogsPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['userlog.view'],
            logType: 'login',
        },
    },
    {
        path: '/settings/log-retention',
        name: 'log-retention',
        component: () => import('@/pages/settings/LogRetentionPage.vue'),
        meta: {
            requiresAuth: true,
            requiresPermissions: ['retention.view'],
        },
    },
    {
        path: '/settings/database-backup',
        name: 'database-backup',
        component: () => import('@/pages/settings/DatabaseBackupPage.vue'),
        meta: {
            requiresAuth: true,
            requiresSystemAdministrator: true,
            requiresPermissions: ['backup.export', 'backup.restore'],
        },
    },
    {
        path: '/settings/logs',
        redirect: { name: 'audit-logs' },
    },
    {
        path: '/lookups',
        redirect: { name: 'personnel-positions' },
    },
    {
        path: '/forbidden',
        name: 'forbidden',
        component: () => import('@/pages/ForbiddenPage.vue'),
        meta: { requiresAuth: true },
    },
    {
        path: '/:pathMatch(.*)*',
        redirect: '/login',
    },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
});

router.beforeEach(async (to) => {
    const auth = useAuth();

    if (!auth.initialized.value) {
        await auth.initialize();
    }

    if (to.meta.requiresAuth && !auth.isAuthenticated.value) {
        return {
            name: 'login',
            query: { redirect: to.fullPath },
        };
    }

    if (to.meta.guestOnly && auth.isAuthenticated.value) {
        if (auth.mustChangePassword.value) {
            return { name: 'change-password' };
        }

        return { name: 'dashboard' };
    }

    if (
        auth.isAuthenticated.value
        && auth.mustChangePassword.value
        && !to.meta.allowWhileMustChangePassword
    ) {
        return { name: 'change-password' };
    }

    if (!auth.canAccessRoute(to.meta)) {
        return { name: 'dashboard' };
    }

    return true;
});

export default router;

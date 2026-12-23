<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use LjHoliday\App\Acquisition\PlatformAdapterRegistry;
use LjHoliday\App\Acquisition\SocialListeningService;
use LjHoliday\App\Admin\AdminAuthMiddleware;
use LjHoliday\App\Admin\AdminSession;
use LjHoliday\App\Admin\LoginAttemptRepository;
use LjHoliday\App\Agent\AgentActionExecutor;
use LjHoliday\App\Agent\AgentProposalRepository;
use LjHoliday\App\Agent\AgentService;
use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;
use LjHoliday\App\Agent\BraveSearchProvider;
use LjHoliday\App\Agent\CommercialResearchService;
use LjHoliday\App\Agent\ModelRouter;
use LjHoliday\App\Agent\ModelTier;
use LjHoliday\App\Agent\ObjectiveRepository;
use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Agent\PageContentFetcher;
use LjHoliday\App\Agent\ProductPresentationValidator;
use LjHoliday\App\Agent\ResearchEvidenceRepository;
use LjHoliday\App\Agent\SearchProvider;
use LjHoliday\App\Agent\SitePresentationValidator;
use LjHoliday\App\Agent\WebsiteInspectionService;
use LjHoliday\App\Agent\WebsiteInspector;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\AdministrativeExpenseRepository;
use LjHoliday\App\Business\EngineeringTicketRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\OperationalSettings;
use LjHoliday\App\Business\OwnerNotificationService;
use LjHoliday\App\Business\PageViewRepository;
use LjHoliday\App\Business\ProductPresentationRepository;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Business\SitePageRepository;
use LjHoliday\App\Business\SiteRepository;
use LjHoliday\App\Business\WebsiteInspectionRepository;
use LjHoliday\App\Commerce\CheckoutService;
use LjHoliday\App\Commerce\OrderRepository;
use LjHoliday\App\Commerce\ShelfpressReconciliationService;
use LjHoliday\App\Commerce\StripeGateway;
use LjHoliday\App\Commerce\StripeProductService;
use LjHoliday\App\Communications\ContactRepository;
use LjHoliday\App\Communications\ConversationRepository;
use LjHoliday\App\Communications\IdentityResolver;
use LjHoliday\App\Communications\Mailer;
use LjHoliday\App\Communications\MessageRepository;
use LjHoliday\App\Communications\OutboundMessageService;
use LjHoliday\App\Communications\SuppressionRepository;
use LjHoliday\App\Controller\AdminAuthController;
use LjHoliday\App\Database\Connection;
use LjHoliday\App\Tasks\Handlers\AgentReasoningHandler;
use LjHoliday\App\Tasks\Handlers\IngestMailHandler;
use LjHoliday\App\Tasks\Handlers\ReconcileShelfpressHandler;
use LjHoliday\App\Tasks\TaskQueue;
use LjHoliday\Framework\Application;
use LjHoliday\Framework\Container\Container;
use LjHoliday\Framework\View\View;

define('BASE_PATH', dirname(__DIR__));

require BASE_PATH . '/vendor/autoload.php';

Dotenv::createImmutable(BASE_PATH)->safeLoad();
$config = require BASE_PATH . '/config/config.php';

$app = new Application($config);

// Lazy: routes and commands that never touch the database never open a connection.
$pdo = null;
$app->container()->bind(PDO::class, static function () use (&$pdo, $config): PDO {
    return $pdo ??= Connection::make($config['database']);
});
$app->container()->singleton(StripeGateway::class, new StripeGateway($config['commerce']));
$app->container()->singleton(
    \LjHoliday\App\Commerce\ProvenanceDisclosureStripeGateway::class,
    new \LjHoliday\App\Commerce\ProvenanceDisclosureStripeGateway($config['provenance_disclosure']),
);
$app->container()->bind(CheckoutService::class, static function (Container $c) use ($config): CheckoutService {
    return new CheckoutService(
        $c->get(PDO::class),
        $c->get(StripeGateway::class),
        $c->get(OrderRepository::class),
        $config['app']['url'],
        $config['commerce']['stripe_webhook_secret'],
    );
});
$app->container()->singleton(Mailer::class, new Mailer($config['communications']));
$app->container()->bind(OwnerNotificationService::class, static function (Container $c) use ($config): OwnerNotificationService {
    return new OwnerNotificationService(
        $c->get(Mailer::class),
        $c->get(ActivityLog::class),
        $config['communications']['owner_notification_email'],
        $config['communications']['identities']['info'],
    );
});
$app->container()->singleton(IdentityResolver::class, new IdentityResolver($config['communications']['identities']));
$app->container()->bind(OutboundMessageService::class, static function (Container $c) use ($config): OutboundMessageService {
    return new OutboundMessageService(
        $c->get(ContactRepository::class),
        $c->get(ConversationRepository::class),
        $c->get(MessageRepository::class),
        $c->get(SuppressionRepository::class),
        $c->get(TaskQueue::class),
        $config['communications']['outbound_enabled'],
        $config['communications']['identities'],
    );
});
$app->container()->bind(IngestMailHandler::class, static function (Container $c) use ($config): IngestMailHandler {
    return new IngestMailHandler(
        $config['communications']['imap'],
        $c->get(IdentityResolver::class),
        $c->get(ContactRepository::class),
        $c->get(ConversationRepository::class),
        $c->get(MessageRepository::class),
        $c->get(SuppressionRepository::class),
        $c->get(TaskQueue::class),
        $c->get(ActivityLog::class),
    );
});

$app->container()->singleton(ModelRouter::class, new ModelRouter($config['model'], new ArtifactGeneratorRegistry()));
$app->container()->singleton(SearchProvider::class, new BraveSearchProvider($config['research']));
$app->container()->singleton(PlatformAdapterRegistry::class, new PlatformAdapterRegistry($config['acquisition']));
$app->container()->bind(SocialListeningService::class, static function (Container $c) use ($config): SocialListeningService {
    return new SocialListeningService(
        $c->get(PlatformAdapterRegistry::class),
        $c->get(\LjHoliday\App\Business\SocialAccountRepository::class),
        $c->get(\LjHoliday\App\Business\DiscoveryRepository::class),
        $c->get(AgentProposalRepository::class),
        $c->get(OperationalSettings::class),
        $c->get(LedgerRepository::class),
        $c->get(AdministrativeExpenseRepository::class),
        $config['acquisition']['listening_cost_cents_per_call'],
    );
});
$app->container()->bind(AgentActionExecutor::class, static function (Container $c) use ($config): AgentActionExecutor {
    return new AgentActionExecutor(
        $c->get(ContactRepository::class),
        $c->get(ConversationRepository::class),
        $c->get(OutboundMessageService::class),
        $c->get(ActivityLog::class),
        $c->get(ObjectiveRepository::class),
        $c->get(OpportunityRepository::class),
        $c->get(ProductRepository::class),
        $c->get(ResearchEvidenceRepository::class),
        $c->get(CommercialResearchService::class),
        $c->get(StripeProductService::class),
        $c->get(OperationalSettings::class),
        $config['paths']['storage'] . '/products',
        $c->get(ArtifactGeneratorRegistry::class),
        $c->get(WebsiteInspectionService::class),
        $c->get(SiteRepository::class),
        $c->get(SitePageRepository::class),
        $c->get(SitePresentationValidator::class),
        $c->get(ProductPresentationRepository::class),
        $c->get(ProductPresentationValidator::class),
        $c->get(EngineeringTicketRepository::class),
        $c->get(SocialListeningService::class),
        $c->get(\LjHoliday\App\Business\DiscoveryRepository::class),
        $c->get(\LjHoliday\App\Business\CommunityRepository::class),
        $c->get(\LjHoliday\App\Business\BusinessRepository::class),
        $c->get(\LjHoliday\App\Business\CampaignRepository::class),
        $c->get(\LjHoliday\App\Acquisition\PublicationService::class),
        $c->get(\LjHoliday\App\Business\ReferralRepository::class),
    );
});
$app->container()->bind(AgentService::class, static function (Container $c): AgentService {
    return new AgentService(
        $c->get(ModelRouter::class),
        $c->get(AgentProposalRepository::class),
        $c->get(AgentActionExecutor::class),
        $c->get(OperationalSettings::class),
        $c->get(ActivityLog::class),
        $c->get(LedgerRepository::class),
        $c->get(AdministrativeExpenseRepository::class),
    );
});
$app->container()->bind(ShelfpressReconciliationService::class, static function (Container $c): ShelfpressReconciliationService {
    return new ShelfpressReconciliationService(
        $c->get(StripeGateway::class),
        $c->get(LedgerRepository::class),
        $c->get(\LjHoliday\App\Business\ReferralRepository::class),
        $c->get(\LjHoliday\App\Business\BusinessRepository::class),
    );
});
$app->container()->bind(StripeProductService::class, static function (Container $c): StripeProductService {
    return new StripeProductService($c->get(StripeGateway::class));
});
$app->container()->bind(PageContentFetcher::class, static function () use ($config): PageContentFetcher {
    return new PageContentFetcher($config['research']['allow_private_hosts']);
});
$app->container()->bind(WebsiteInspector::class, static function () use ($config): WebsiteInspector {
    return new WebsiteInspector([
        'api_key' => $config['research']['pagespeed_api_key'],
        'api_base' => $config['research']['pagespeed_api_base'],
    ]);
});
$app->container()->bind(WebsiteInspectionService::class, static function (Container $c) use ($config): WebsiteInspectionService {
    return new WebsiteInspectionService(
        $c->get(WebsiteInspector::class),
        $c->get(WebsiteInspectionRepository::class),
        $c->get(AgentProposalRepository::class),
        $c->get(OperationalSettings::class),
        $c->get(LedgerRepository::class),
        $c->get(AdministrativeExpenseRepository::class),
        $config['research']['website_inspection_cost_cents_per_call'],
    );
});
$app->container()->bind(CommercialResearchService::class, static function (Container $c) use ($config): CommercialResearchService {
    return new CommercialResearchService(
        $c->get(SearchProvider::class),
        $c->get(ResearchEvidenceRepository::class),
        $c->get(PageContentFetcher::class),
        $c->get(AgentProposalRepository::class),
        $c->get(OperationalSettings::class),
        $c->get(LedgerRepository::class),
        $c->get(AdministrativeExpenseRepository::class),
        $config['research']['cost_cents_per_query'],
    );
});
$app->container()->bind(ReconcileShelfpressHandler::class, static function (Container $c): ReconcileShelfpressHandler {
    return new ReconcileShelfpressHandler(
        $c->get(ShelfpressReconciliationService::class),
        $c->get(OperationalSettings::class),
        $c->get(TaskQueue::class),
        $c->get(ActivityLog::class),
    );
});
$app->container()->bind(AgentReasoningHandler::class, static function (Container $c): AgentReasoningHandler {
    return new AgentReasoningHandler(
        $c->get(ObjectiveRepository::class),
        $c->get(OpportunityRepository::class),
        $c->get(AgentProposalRepository::class),
        $c->get(AgentService::class),
        $c->get(TaskQueue::class),
        $c->get(ActivityLog::class),
        $c->get(LedgerRepository::class),
        $c->get(ProductRepository::class),
        $c->get(ResearchEvidenceRepository::class),
        $c->get(OperationalSettings::class),
        $c->get(AdministrativeExpenseRepository::class),
        $c->get(ArtifactGeneratorRegistry::class),
        $c->get(SiteRepository::class),
        $c->get(WebsiteInspectionRepository::class),
        $c->get(ProductPresentationRepository::class),
        $c->get(EngineeringTicketRepository::class),
        $c->get(PageViewRepository::class),
        $c->get(\LjHoliday\App\Commerce\OrderRepository::class),
        $c->get(\LjHoliday\App\Business\BusinessRepository::class),
        $c->get(\LjHoliday\App\Business\SocialAccountRepository::class),
        $c->get(\LjHoliday\App\Business\DiscoveryRepository::class),
        $c->get(\LjHoliday\App\Business\CampaignRepository::class),
        $c->get(\LjHoliday\App\Business\CommunityRepository::class),
        $c->get(\LjHoliday\App\Business\ReferralRepository::class),
    );
});

$app->container()->bind(AdminSession::class, static function () use ($config): AdminSession {
    return new AdminSession(
        $config['admin']['session_idle_minutes'],
        $config['admin']['session_absolute_hours'],
        $config['app']['environment'] === 'production',
    );
});
$app->container()->bind(AdminAuthController::class, static function (Container $c) use ($config): AdminAuthController {
    return new AdminAuthController(
        $c->get(AdminSession::class),
        $c->get(LoginAttemptRepository::class),
        $c->get(View::class),
        $config['admin']['password_hash'],
        $config['admin']['login_max_attempts'],
        $config['admin']['login_lockout_minutes'],
    );
});
$app->middleware($app->container()->get(AdminAuthMiddleware::class));

(require BASE_PATH . '/routes/web.php')($app);

return $app;

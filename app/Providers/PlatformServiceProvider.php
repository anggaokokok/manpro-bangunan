<?php

namespace App\Providers;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractAmendment;
use App\Domains\Contract\Models\ContractGuarantee;
use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Models\ProjectHandover;
use App\Domains\Contract\Models\Tender;
use App\Domains\Contract\Models\TenderBid;
use App\Domains\Contract\Models\TenderClarification;
use App\Domains\Contract\Models\TenderParticipant;
use App\Domains\Contract\Policies\ContractAmendmentPolicy;
use App\Domains\Contract\Policies\ContractGuaranteePolicy;
use App\Domains\Contract\Policies\ContractPolicy;
use App\Domains\Contract\Policies\ProjectHandoverPolicy;
use App\Domains\Contract\Policies\ProjectPolicy;
use App\Domains\Contract\Policies\TenderBidPolicy;
use App\Domains\Contract\Policies\TenderClarificationPolicy;
use App\Domains\Contract\Policies\TenderParticipantPolicy;
use App\Domains\Contract\Policies\TenderPolicy;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Models\DocumentTransmittal;
use App\Domains\Documents\Models\DocumentTransmittalLine;
use App\Domains\Documents\Models\ProjectCorrespondence;
use App\Domains\Documents\Policies\DocumentAttachmentPolicy;
use App\Domains\Documents\Policies\DocumentTransmittalLinePolicy;
use App\Domains\Documents\Policies\DocumentTransmittalPolicy;
use App\Domains\Documents\Policies\ProjectCorrespondencePolicy;
use App\Domains\Engineering\Approvals\RabRevisionApprovalHandler;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Models\ScheduleCurvePoint;
use App\Domains\Engineering\Models\ScheduleMilestone;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Engineering\Models\ScheduleTaskDependency;
use App\Domains\Engineering\Models\ScheduleTaskRabAllocation;
use App\Domains\Engineering\Policies\RabItemPolicy;
use App\Domains\Engineering\Policies\RabRevisionPolicy;
use App\Domains\Engineering\Policies\ScheduleCurvePointPolicy;
use App\Domains\Engineering\Policies\ScheduleMilestonePolicy;
use App\Domains\Engineering\Policies\ScheduleTaskDependencyPolicy;
use App\Domains\Engineering\Policies\ScheduleTaskPolicy;
use App\Domains\Engineering\Policies\ScheduleTaskRabAllocationPolicy;
use App\Domains\Field\Approvals\OpnamePeriodApprovalHandler;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\FieldSyncConflict;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Field\Policies\DailyReportPolicy;
use App\Domains\Field\Policies\FieldSyncConflictPolicy;
use App\Domains\Field\Policies\OpnamePeriodPolicy;
use App\Domains\Field\Policies\ProgressEntryPolicy;
use App\Domains\FieldHR\Models\Attendance;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\FieldHR\Policies\AttendancePolicy;
use App\Domains\FieldHR\Policies\PayrollEntryPolicy;
use App\Domains\Finance\Approvals\InvoiceApprovalHandler;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Models\InvoiceLine;
use App\Domains\Finance\Policies\FinancialTransactionPolicy;
use App\Domains\Finance\Policies\InvoiceLinePolicy;
use App\Domains\Finance\Policies\InvoicePolicy;
use App\Domains\HSE\Models\Incident;
use App\Domains\HSE\Models\SafetyInspection;
use App\Domains\HSE\Models\ToolboxMeeting;
use App\Domains\HSE\Policies\IncidentPolicy;
use App\Domains\HSE\Policies\SafetyInspectionPolicy;
use App\Domains\HSE\Policies\ToolboxMeetingPolicy;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Role;
use App\Domains\Master\Models\User;
use App\Domains\Master\Policies\BranchPolicy;
use App\Domains\Master\Policies\CompanyPolicy;
use App\Domains\Master\Policies\RolePolicy;
use App\Domains\Master\Policies\UserPolicy;
use App\Domains\Notifications\Console\ScanNotificationsCommand;
use App\Domains\Notifications\Contracts\WhatsAppGateway;
use App\Domains\Notifications\Drivers\FakeWhatsAppGateway;
use App\Domains\Notifications\Drivers\HttpWhatsAppGateway;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Notifications\Policies\NotificationLogPolicy;
use App\Domains\Platform\Approvals\Models\ApprovalChainConfig;
use App\Domains\Platform\Approvals\Models\ApprovalDelegation;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Policies\ApprovalChainConfigPolicy;
use App\Domains\Platform\Approvals\Policies\ApprovalDelegationPolicy;
use App\Domains\Platform\Approvals\Policies\ApprovalRequestPolicy;
use App\Domains\Platform\Approvals\Services\ApprovalSubjectHandlerRegistry;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Audit\Policies\AuditLogPolicy;
use App\Domains\Platform\Backup\Console\BackupCommand;
use App\Domains\Platform\Backup\Console\RestoreTestCommand;
use App\Domains\Platform\Numbering\Models\DocumentNumberTemplate;
use App\Domains\Platform\Numbering\Policies\DocumentNumberTemplatePolicy;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Platform\Periods\Policies\ProjectPeriodPolicy;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Procurement\Approvals\MaterialApprovalApprovalHandler;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Models\GoodsReceiptLine;
use App\Domains\Procurement\Models\MaterialApproval;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\PurchaseRequest;
use App\Domains\Procurement\Models\PurchaseRequestLine;
use App\Domains\Procurement\Models\StockMovement;
use App\Domains\Procurement\Models\StockOpname;
use App\Domains\Procurement\Models\StockOpnameLine;
use App\Domains\Procurement\Policies\GoodsReceiptLinePolicy;
use App\Domains\Procurement\Policies\GoodsReceiptPolicy;
use App\Domains\Procurement\Policies\MaterialApprovalPolicy;
use App\Domains\Procurement\Policies\PayablePolicy;
use App\Domains\Procurement\Policies\PurchaseOrderLinePolicy;
use App\Domains\Procurement\Policies\PurchaseOrderPolicy;
use App\Domains\Procurement\Policies\PurchaseRequestLinePolicy;
use App\Domains\Procurement\Policies\PurchaseRequestPolicy;
use App\Domains\Procurement\Policies\StockMovementPolicy;
use App\Domains\Procurement\Policies\StockOpnameLinePolicy;
use App\Domains\Procurement\Policies\StockOpnamePolicy;
use App\Domains\Quality\Models\LabTest;
use App\Domains\Quality\Models\NonConformance;
use App\Domains\Quality\Models\QualityInspection;
use App\Domains\Quality\Models\QualityPlan;
use App\Domains\Quality\Policies\LabTestPolicy;
use App\Domains\Quality\Policies\NonConformancePolicy;
use App\Domains\Quality\Policies\QualityInspectionPolicy;
use App\Domains\Quality\Policies\QualityPlanPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class PlatformServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CompanyContext::class);
        $this->app->singleton(ApprovalSubjectHandlerRegistry::class);
        // Gateway WhatsApp swappable (Task 5 Tahap 8): driver fake
        // hanya untuk test/config eksplisit; default http. Test
        // mengikat fake secara eksplisit lewat app()->instance(...)
        // walau config default http.
        $this->app->bind(
            WhatsAppGateway::class,
            static fn (): WhatsAppGateway => config('services.whatsapp.driver') === 'fake'
                ? app(FakeWhatsAppGateway::class)
                : app(HttpWhatsAppGateway::class),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Company::class, CompanyPolicy::class);
        Gate::policy(Branch::class, BranchPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(AuditLog::class, AuditLogPolicy::class);
        Gate::policy(DocumentNumberTemplate::class, DocumentNumberTemplatePolicy::class);
        Gate::policy(ProjectPeriod::class, ProjectPeriodPolicy::class);
        Gate::policy(DocumentAttachment::class, DocumentAttachmentPolicy::class);
        Gate::policy(DocumentTransmittal::class, DocumentTransmittalPolicy::class);
        Gate::policy(DocumentTransmittalLine::class, DocumentTransmittalLinePolicy::class);
        Gate::policy(ProjectCorrespondence::class, ProjectCorrespondencePolicy::class);
        Gate::policy(ApprovalRequest::class, ApprovalRequestPolicy::class);
        Gate::policy(ApprovalChainConfig::class, ApprovalChainConfigPolicy::class);
        Gate::policy(ApprovalDelegation::class, ApprovalDelegationPolicy::class);
        Gate::policy(Project::class, ProjectPolicy::class);
        Gate::policy(ProjectHandover::class, ProjectHandoverPolicy::class);
        Gate::policy(Contract::class, ContractPolicy::class);
        Gate::policy(ContractAmendment::class, ContractAmendmentPolicy::class);
        Gate::policy(ContractGuarantee::class, ContractGuaranteePolicy::class);
        Gate::policy(Tender::class, TenderPolicy::class);
        Gate::policy(TenderParticipant::class, TenderParticipantPolicy::class);
        Gate::policy(TenderBid::class, TenderBidPolicy::class);
        Gate::policy(TenderClarification::class, TenderClarificationPolicy::class);
        Gate::policy(RabRevision::class, RabRevisionPolicy::class);
        Gate::policy(RabItem::class, RabItemPolicy::class);
        Gate::policy(ScheduleTask::class, ScheduleTaskPolicy::class);
        Gate::policy(ScheduleMilestone::class, ScheduleMilestonePolicy::class);
        Gate::policy(ScheduleTaskDependency::class, ScheduleTaskDependencyPolicy::class);
        Gate::policy(ScheduleTaskRabAllocation::class, ScheduleTaskRabAllocationPolicy::class);
        Gate::policy(ScheduleCurvePoint::class, ScheduleCurvePointPolicy::class);
        Gate::policy(PurchaseRequest::class, PurchaseRequestPolicy::class);
        Gate::policy(PurchaseRequestLine::class, PurchaseRequestLinePolicy::class);
        Gate::policy(MaterialApproval::class, MaterialApprovalPolicy::class);
        Gate::policy(PurchaseOrder::class, PurchaseOrderPolicy::class);
        Gate::policy(PurchaseOrderLine::class, PurchaseOrderLinePolicy::class);
        Gate::policy(StockMovement::class, StockMovementPolicy::class);
        Gate::policy(GoodsReceipt::class, GoodsReceiptPolicy::class);
        Gate::policy(GoodsReceiptLine::class, GoodsReceiptLinePolicy::class);
        Gate::policy(StockOpname::class, StockOpnamePolicy::class);
        Gate::policy(StockOpnameLine::class, StockOpnameLinePolicy::class);
        Gate::policy(Payable::class, PayablePolicy::class);
        Gate::policy(DailyReport::class, DailyReportPolicy::class);
        Gate::policy(ProgressEntry::class, ProgressEntryPolicy::class);
        Gate::policy(OpnamePeriod::class, OpnamePeriodPolicy::class);
        Gate::policy(FieldSyncConflict::class, FieldSyncConflictPolicy::class);
        Gate::policy(QualityPlan::class, QualityPlanPolicy::class);
        Gate::policy(QualityInspection::class, QualityInspectionPolicy::class);
        Gate::policy(LabTest::class, LabTestPolicy::class);
        Gate::policy(NonConformance::class, NonConformancePolicy::class);
        Gate::policy(SafetyInspection::class, SafetyInspectionPolicy::class);
        Gate::policy(Incident::class, IncidentPolicy::class);
        Gate::policy(ToolboxMeeting::class, ToolboxMeetingPolicy::class);
        Gate::policy(Attendance::class, AttendancePolicy::class);
        Gate::policy(PayrollEntry::class, PayrollEntryPolicy::class);
        Gate::policy(FinancialTransaction::class, FinancialTransactionPolicy::class);
        Gate::policy(Invoice::class, InvoicePolicy::class);
        Gate::policy(InvoiceLine::class, InvoiceLinePolicy::class);
        Gate::policy(NotificationLog::class, NotificationLogPolicy::class);
        app(ApprovalSubjectHandlerRegistry::class)->register(
            RabRevision::class,
            app(RabRevisionApprovalHandler::class),
        );

        app(ApprovalSubjectHandlerRegistry::class)->register(
            MaterialApproval::class,
            app(MaterialApprovalApprovalHandler::class),
        );

        app(ApprovalSubjectHandlerRegistry::class)->register(
            OpnamePeriod::class,
            app(OpnamePeriodApprovalHandler::class),
        );

        app(ApprovalSubjectHandlerRegistry::class)->register(
            Invoice::class,
            app(InvoiceApprovalHandler::class),
        );

        if ($this->app->runningInConsole()) {
            $this->commands([BackupCommand::class, RestoreTestCommand::class, ScanNotificationsCommand::class]);
        }

        Gate::before(function (mixed $user, string $ability): ?bool {
            if ($user instanceof User
                && $user->company_id === null
                && $user->hasRole('Direksi')) {
                return true;
            }

            return null;
        });
    }
}

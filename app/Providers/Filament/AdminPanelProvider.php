<?php

namespace App\Providers\Filament;

use App\Domains\Contract\Filament\Resources\ContractAmendmentResource;
use App\Domains\Contract\Filament\Resources\ContractResource;
use App\Domains\Contract\Filament\Resources\ProjectResource;
use App\Domains\Contract\Filament\Resources\TenderBidResource;
use App\Domains\Contract\Filament\Resources\TenderClarificationResource;
use App\Domains\Contract\Filament\Resources\TenderResource;
use App\Domains\Documents\Filament\Resources\DocumentAttachmentResource;
use App\Domains\Documents\Filament\Resources\DocumentRegisterResource;
use App\Domains\Documents\Filament\Resources\DocumentTransmittalResource;
use App\Domains\Documents\Filament\Resources\ProjectCorrespondenceResource;
use App\Domains\Engineering\Filament\Resources\RabItemResource;
use App\Domains\Engineering\Filament\Resources\RabRevisionResource;
use App\Domains\Engineering\Filament\Resources\ScheduleCurvePointResource;
use App\Domains\Engineering\Filament\Resources\ScheduleMilestoneResource;
use App\Domains\Engineering\Filament\Resources\ScheduleTaskDependencyResource;
use App\Domains\Engineering\Filament\Resources\ScheduleTaskRabAllocationResource;
use App\Domains\Engineering\Filament\Resources\ScheduleTaskResource;
use App\Domains\Engineering\Filament\Resources\ShopDrawingResource;
use App\Domains\Engineering\Filament\Resources\TechnicalSpecificationResource;
use App\Domains\Field\Filament\Resources\DailyReportResource;
use App\Domains\Field\Filament\Resources\FieldSyncConflictResource;
use App\Domains\Field\Filament\Resources\OpnamePeriodResource;
use App\Domains\Field\Filament\Resources\ProgressEntryResource;
use App\Domains\FieldHR\Filament\Resources\AttendanceResource;
use App\Domains\FieldHR\Filament\Resources\PayrollEntryResource;
use App\Domains\Finance\Filament\Pages\BudgetActualPage;
use App\Domains\Finance\Filament\Resources\FinancialTransactionResource;
use App\Domains\Finance\Filament\Resources\InvoiceResource;
use App\Domains\HSE\Filament\Resources\IncidentResource;
use App\Domains\HSE\Filament\Resources\SafetyInspectionResource;
use App\Domains\HSE\Filament\Resources\ToolboxMeetingResource;
use App\Domains\Master\Filament\Resources\BranchResource;
use App\Domains\Master\Filament\Resources\ClientResource;
use App\Domains\Master\Filament\Resources\CompanyResource;
use App\Domains\Master\Filament\Resources\EquipmentResource;
use App\Domains\Master\Filament\Resources\MaterialCategoryResource;
use App\Domains\Master\Filament\Resources\MaterialResource;
use App\Domains\Master\Filament\Resources\RoleResource;
use App\Domains\Master\Filament\Resources\SubcontractorResource;
use App\Domains\Master\Filament\Resources\SupplierResource;
use App\Domains\Master\Filament\Resources\UnitResource;
use App\Domains\Master\Filament\Resources\UserResource;
use App\Domains\Master\Filament\Resources\WorkerResource;
use App\Domains\Master\Filament\Resources\WorkItemCategoryResource;
use App\Domains\Master\Filament\Resources\WorkItemResource;
use App\Domains\Notifications\Filament\Resources\NotificationLogResource;
use App\Domains\Platform\Approvals\Filament\Resources\ApprovalChainConfigResource;
use App\Domains\Platform\Approvals\Filament\Resources\ApprovalDelegationResource;
use App\Domains\Platform\Approvals\Filament\Resources\ApprovalRequestResource;
use App\Domains\Platform\Audit\Filament\Resources\AuditLogResource;
use App\Domains\Platform\Http\Middleware\SetCompanyContext;
use App\Domains\Platform\Numbering\Filament\Resources\DocumentNumberTemplateResource;
use App\Domains\Platform\Periods\Filament\Resources\ProjectPeriodResource;
use App\Domains\Procurement\Filament\Resources\GoodsReceiptResource;
use App\Domains\Procurement\Filament\Resources\MaterialApprovalResource;
use App\Domains\Procurement\Filament\Resources\PayableResource;
use App\Domains\Procurement\Filament\Resources\PurchaseOrderResource;
use App\Domains\Procurement\Filament\Resources\PurchaseRequestResource;
use App\Domains\Procurement\Filament\Resources\StockMovementResource;
use App\Domains\Procurement\Filament\Resources\StockOpnameResource;
use App\Domains\Quality\Filament\Resources\LabTestResource;
use App\Domains\Quality\Filament\Resources\NonConformanceResource;
use App\Domains\Quality\Filament\Resources\QualityInspectionResource;
use App\Domains\Quality\Filament\Resources\QualityPlanResource;
use App\Domains\Reports\Filament\Pages\OwnerReportPage;
use App\Domains\Reports\Filament\Pages\SCurvePage;
use App\Domains\Reports\Filament\Widgets\AttentionProjectsWidget;
use App\Domains\Reports\Filament\Widgets\DashboardStatsWidget;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->colors([
                'primary' => Color::Amber,
            ])
            ->resources([
                CompanyResource::class,
                BranchResource::class,
                UserResource::class,
                RoleResource::class,
                AuditLogResource::class,
                DocumentNumberTemplateResource::class,
                ProjectPeriodResource::class,
                DocumentAttachmentResource::class,
                DocumentRegisterResource::class,
                DocumentTransmittalResource::class,
                ProjectCorrespondenceResource::class,
                ApprovalRequestResource::class,
                ApprovalChainConfigResource::class,
                ApprovalDelegationResource::class,
                ClientResource::class,
                SupplierResource::class,
                SubcontractorResource::class,
                WorkerResource::class,
                EquipmentResource::class,
                UnitResource::class,
                MaterialCategoryResource::class,
                MaterialResource::class,
                WorkItemCategoryResource::class,
                WorkItemResource::class,
                ProjectResource::class,
                ContractResource::class,
                ContractAmendmentResource::class,
                TenderResource::class,
                TenderBidResource::class,
                TenderClarificationResource::class,
                RabRevisionResource::class,
                RabItemResource::class,
                ScheduleTaskResource::class,
                ScheduleMilestoneResource::class,
                ScheduleTaskDependencyResource::class,
                ScheduleTaskRabAllocationResource::class,
                ScheduleCurvePointResource::class,
                ShopDrawingResource::class,
                TechnicalSpecificationResource::class,
                PurchaseRequestResource::class,
                MaterialApprovalResource::class,
                PurchaseOrderResource::class,
                StockMovementResource::class,
                GoodsReceiptResource::class,
                StockOpnameResource::class,
                PayableResource::class,
                DailyReportResource::class,
                ProgressEntryResource::class,
                OpnamePeriodResource::class,
                FieldSyncConflictResource::class,
                QualityPlanResource::class,
                QualityInspectionResource::class,
                LabTestResource::class,
                NonConformanceResource::class,
                SafetyInspectionResource::class,
                IncidentResource::class,
                ToolboxMeetingResource::class,
                AttendanceResource::class,
                PayrollEntryResource::class,
                FinancialTransactionResource::class,
                InvoiceResource::class,
                NotificationLogResource::class,
            ])
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
                BudgetActualPage::class,
                SCurvePage::class,
                OwnerReportPage::class,
            ])
            ->navigationGroups([
                NavigationGroup::make('Platform & Sistem')->icon(Heroicon::OutlinedCog6Tooth),
                NavigationGroup::make('Master Data')->icon(Heroicon::OutlinedArchiveBox),
                NavigationGroup::make('Proyek & Kontrak')->icon(Heroicon::OutlinedBriefcase),
                NavigationGroup::make('Engineering — RAB, Jadwal & Gambar')->icon(Heroicon::OutlinedDocumentMagnifyingGlass),
                NavigationGroup::make('Dokumen & Korespondensi')->icon(Heroicon::OutlinedFolderOpen),
                NavigationGroup::make('Pengadaan & Gudang')->icon(Heroicon::OutlinedTruck),
                NavigationGroup::make('Lapangan & Progres')->icon(Heroicon::OutlinedClipboardDocumentCheck),
                NavigationGroup::make('Mutu, K3 & SDM')->icon(Heroicon::OutlinedShieldCheck),
                NavigationGroup::make('Keuangan')->icon(Heroicon::OutlinedBanknotes),
                NavigationGroup::make('Laporan & Analisis')->icon(Heroicon::OutlinedChartBar),
            ])
            // Grup berikon + item berikon hanya sah di mode dropdown
            // sidebar ter-collapse (vendor melempar exception bila
            // keduanya tampil bersamaan di sidebar expanded).
            ->sidebarCollapsibleOnDesktop()
            ->globalSearchKeyBindings(['command+k'])
            ->globalSearchFieldKeyBindingSuffix()
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
                DashboardStatsWidget::class,
                AttentionProjectsWidget::class,
            ])
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                SetCompanyContext::class,
            ]);
    }
}

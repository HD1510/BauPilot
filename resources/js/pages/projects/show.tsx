import { Head, Link, router, useForm } from '@inertiajs/react';
import { Link2, Pencil, Plus, Trash2, Unlink } from 'lucide-react';
import { useState } from 'react';
import { confirmDelete } from '@/lib/confirm-delete';
import { DocumentsSection } from '@/components/documents-section';
import type { DocumentItem } from '@/components/documents-section';
import Heading from '@/components/heading';
import { PartnerMails } from '@/components/inbox/partner-mails';
import type { PartnerMail } from '@/components/inbox/partner-mails';
import { RevealForm } from '@/components/reveal-form';
import { NotesSection } from '@/components/projects/notes-section';
import type { NoteItem } from '@/components/projects/notes-section';
import { TasksSection } from '@/components/projects/tasks-section';
import type { TaskItem } from '@/components/projects/tasks-section';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { formatDate, formatEUR } from '@/lib/format';

type Appointment = { id: number; on_date: string; label: string };
type ChangeOrderRow = {
    id: number;
    title: string;
    status: string;
    status_label: string;
    amount_net: string | null;
};
type ExternalOfferRow = {
    id: number;
    title: string;
    supplier: string | null;
    amount_net: string | null;
    status: string;
    status_label: string;
    valid_until: string | null;
};
type OpenItemRow = {
    id: number;
    number: string;
    doc_type_label: string;
    gross_effective: number;
    due_now: number;
    retained_open: number;
    status: string;
    status_label: string;
};
type IncomingRow = {
    id: number;
    supplier: string | null;
    supplier_invoice_no: string | null;
    gross: string;
    payment_status_label: string;
};

type Figures = {
    revenue_net: number;
    external_costs_net: number;
    hours: number;
    labor_cost: number;
    unrated_hours: number;
    contribution: number;
    margin_percent: number | null;
};

type Props = {
    project: {
        id: number;
        title: string;
        customer: string | null;
        site_address: string | null;
        description: string | null;
        responsible: string | null;
        commissioned_on: string | null;
        started_on: string | null;
        planned_finish_on: string | null;
        finished_on: string | null;
        status: string;
        status_label: string;
        warranty_until: string | null;
        notes: string | null;
    };
    appointments: Appointment[];
    changeOrders: ChangeOrderRow[];
    figures: Figures | null;
    externalOffers: ExternalOfferRow[] | null;
    openItems: OpenItemRow[] | null;
    incomingInvoices: IncomingRow[] | null;
    documents: DocumentItem[];
    tasks: TaskItem[];
    projectNotes: NoteItem[];
    members: { id: number; name: string }[];
    suppliers: { id: number; name: string }[];
    assignableIncoming: { id: number; label: string }[];
    assignableOutgoing: { id: number; label: string }[];
    canWrite: boolean;
    canAttach: boolean;
    canViewFinancials: boolean;
    canManageInvoices: boolean;
    // null: keine Berechtigung für den Posteingang (Rolle Baustelle).
    mails: PartnerMail[] | null;
};

const changeOrderStatuses = [
    { value: 'requested', label: 'Angefragt' },
    { value: 'offered', label: 'Angeboten' },
    { value: 'commissioned', label: 'Beauftragt' },
    { value: 'invoiced', label: 'Verrechnet' },
    { value: 'rejected', label: 'Abgelehnt' },
];

const externalOfferStatuses = [
    { value: 'received', label: 'Erhalten' },
    { value: 'commissioned', label: 'Beauftragt' },
    { value: 'rejected', label: 'Abgelehnt' },
];

export default function ProjectsShow({
    project,
    appointments,
    changeOrders,
    figures,
    externalOffers,
    openItems,
    incomingInvoices,
    documents,
    tasks,
    projectNotes,
    members,
    canWrite,
    canAttach,
    canViewFinancials,
    canManageInvoices,
    suppliers,
    assignableIncoming,
    assignableOutgoing,
    mails,
}: Props) {
    // Sprungleiste: nur Abschnitte, die diese Rolle auch sieht.
    const sections: SectionLink[] = [
        { id: 'termine', label: 'Termine', count: appointments.length },
        {
            id: 'aufgaben',
            label: 'Aufgaben',
            count: tasks.filter((task) => !task.done_at).length,
        },
        { id: 'nachtraege', label: 'Nachträge', count: changeOrders.length },
    ];

    if (canViewFinancials && externalOffers !== null) {
        sections.push({
            id: 'fremdangebote',
            label: 'Fremdangebote',
            count: externalOffers.length,
        });
    }

    if (canViewFinancials && openItems !== null) {
        sections.push({
            id: 'ausgangsrechnungen',
            label: 'Ausgangsrechnungen',
            count: openItems.length,
        });
    }

    if (canViewFinancials && incomingInvoices !== null) {
        sections.push({
            id: 'eingangsrechnungen',
            label: 'Eingangsrechnungen',
            count: incomingInvoices.length,
        });
    }

    if (mails !== null) {
        sections.push({ id: 'emails', label: 'E-Mails', count: mails.length });
    }

    sections.push(
        { id: 'dateien', label: 'Fotos & Dateien', count: documents.length },
        { id: 'notizen', label: 'Notizen', count: projectNotes.length },
    );

    return (
        <>
            <Head title={`Projekt: ${project.title}`} />
            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Heading
                        title={project.title}
                        description={[project.customer, project.site_address]
                            .filter(Boolean)
                            .join(' · ')}
                    />
                    <div className="flex items-center gap-2">
                        <Badge variant="outline">{project.status_label}</Badge>
                        {canWrite && (
                            <Button variant="outline" asChild>
                                <Link href={`/projects/${project.id}/edit`}>
                                    <Pencil className="size-4" />
                                    Bearbeiten
                                </Link>
                            </Button>
                        )}
                    </div>
                </div>

                <div className="grid max-w-3xl grid-cols-2 gap-x-8 gap-y-1 text-sm md:grid-cols-3">
                    <Fact label="Verantwortlich" value={project.responsible} />
                    <Fact
                        label="Beauftragt"
                        value={formatDate(project.commissioned_on)}
                    />
                    <Fact
                        label="Begonnen"
                        value={formatDate(project.started_on)}
                    />
                    <Fact
                        label="Geplantes Ende"
                        value={formatDate(project.planned_finish_on)}
                    />
                    <Fact
                        label="Fertiggestellt"
                        value={formatDate(project.finished_on)}
                    />
                    <Fact
                        label="Gewährleistung bis"
                        value={formatDate(project.warranty_until)}
                    />
                </div>
                {project.description && (
                    <p className="max-w-3xl text-sm text-muted-foreground">
                        {project.description}
                    </p>
                )}

                {/* Projektzahlen mit Deckungsbeitrag (M8) — nur Finanzrollen */}
                {figures && (
                    <div className="flex max-w-3xl flex-wrap gap-3">
                        <FigureTile
                            label="Erlöse (netto)"
                            value={formatEUR(figures.revenue_net)}
                        />
                        <FigureTile
                            label="Fremdkosten (netto)"
                            value={formatEUR(figures.external_costs_net)}
                        />
                        <FigureTile
                            label={`Lohnkosten (${figures.hours.toLocaleString('de-AT')} h)`}
                            value={formatEUR(figures.labor_cost)}
                            hint={
                                figures.unrated_hours > 0
                                    ? `${figures.unrated_hours.toLocaleString('de-AT')} h ohne Stundensatz`
                                    : undefined
                            }
                        />
                        <FigureTile
                            label={`Deckungsbeitrag${figures.margin_percent !== null ? ` (${figures.margin_percent.toLocaleString('de-AT')} %)` : ''}`}
                            value={formatEUR(figures.contribution)}
                            negative={figures.contribution < 0}
                        />
                    </div>
                )}

                <SectionNav sections={sections} />

                <Separator id="termine" className="scroll-mt-16" />

                {/* Termine */}
                <Heading
                    variant="small"
                    title="Termine"
                    description="Erscheinen auch in der Fristenliste am Dashboard"
                />
                <div className="grid max-w-xl gap-2">
                    {appointments.map((appointment) => (
                        <div
                            key={appointment.id}
                            className="flex items-center gap-3 rounded-lg border border-sidebar-border/70 p-3 dark:border-sidebar-border"
                        >
                            <span className="flex-1 font-medium">
                                {appointment.label}
                            </span>
                            <span className="text-sm text-muted-foreground">
                                {formatDate(appointment.on_date)}
                            </span>
                            {canWrite && (
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    aria-label={`${appointment.label} entfernen`}
                                    onClick={() =>
                                        confirmDelete(
                                            `/projects/${project.id}/appointments/${appointment.id}`,
                                            `Termin „${appointment.label}“ wirklich entfernen?`,
                                        )
                                    }
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            )}
                        </div>
                    ))}
                    {appointments.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            Keine Termine.
                        </p>
                    )}
                </div>
                {canWrite && (
                    <RevealForm label="Termin">
                        <AddAppointmentForm projectId={project.id} />
                    </RevealForm>
                )}

                <Separator id="aufgaben" className="scroll-mt-16" />

                {/* Aufgaben & Mängel (M7) */}
                <TasksSection
                    projectId={project.id}
                    tasks={tasks}
                    members={members}
                />

                <Separator id="nachtraege" className="scroll-mt-16" />

                {/* Nachträge */}
                <Heading
                    variant="small"
                    title="Nachträge"
                    description={
                        canViewFinancials
                            ? 'Zusatzaufträge mit Status und Betrag'
                            : 'Zusatzaufträge mit Status'
                    }
                />
                <div className="grid max-w-xl gap-2">
                    {changeOrders.map((changeOrder) => (
                        <div
                            key={changeOrder.id}
                            className="flex items-center gap-3 rounded-lg border border-sidebar-border/70 p-3 dark:border-sidebar-border"
                        >
                            <div className="flex-1">
                                <div className="font-medium">
                                    {changeOrder.title}
                                </div>
                                {canViewFinancials &&
                                    changeOrder.amount_net && (
                                        <div className="text-sm text-muted-foreground">
                                            {formatEUR(changeOrder.amount_net)}{' '}
                                            netto
                                        </div>
                                    )}
                            </div>
                            {canWrite ? (
                                <Select
                                    defaultValue={changeOrder.status}
                                    onValueChange={(status) =>
                                        router.patch(
                                            `/projects/${project.id}/change-orders/${changeOrder.id}`,
                                            {
                                                status,
                                                amount_net:
                                                    changeOrder.amount_net,
                                            },
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    <SelectTrigger
                                        className="w-40"
                                        aria-label={`Status von ${changeOrder.title}`}
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {changeOrderStatuses.map((status) => (
                                            <SelectItem
                                                key={status.value}
                                                value={status.value}
                                            >
                                                {status.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            ) : (
                                <Badge variant="outline">
                                    {changeOrder.status_label}
                                </Badge>
                            )}
                        </div>
                    ))}
                    {changeOrders.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            Keine Nachträge.
                        </p>
                    )}
                </div>
                {canWrite && (
                    <RevealForm label="Nachtrag">
                        <AddChangeOrderForm
                            projectId={project.id}
                            showAmount={canViewFinancials}
                        />
                    </RevealForm>
                )}

                {canViewFinancials && externalOffers !== null && (
                    <>
                        <Separator
                            id="fremdangebote"
                            className="scroll-mt-16"
                        />
                        <Heading
                            variant="small"
                            title="Fremdangebote"
                            description="Eingeholte Angebote von Lieferanten und Subunternehmern"
                        />
                        <div className="grid max-w-xl gap-2">
                            {externalOffers.map((externalOffer) => (
                                <div
                                    key={externalOffer.id}
                                    className="flex items-center gap-3 rounded-lg border border-sidebar-border/70 p-3 dark:border-sidebar-border"
                                >
                                    <div className="flex-1">
                                        <div className="font-medium">
                                            {externalOffer.title}
                                        </div>
                                        <div className="text-sm text-muted-foreground">
                                            {externalOffer.supplier}
                                            {externalOffer.amount_net &&
                                                ` · ${formatEUR(externalOffer.amount_net)} netto`}
                                            {externalOffer.valid_until &&
                                                ` · gültig bis ${formatDate(externalOffer.valid_until)}`}
                                        </div>
                                    </div>
                                    {canWrite ? (
                                        <Select
                                            defaultValue={externalOffer.status}
                                            onValueChange={(status) =>
                                                router.patch(
                                                    `/projects/${project.id}/external-offers/${externalOffer.id}`,
                                                    { status },
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            <SelectTrigger
                                                className="w-36"
                                                aria-label={`Status von ${externalOffer.title}`}
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {externalOfferStatuses.map(
                                                    (status) => (
                                                        <SelectItem
                                                            key={status.value}
                                                            value={status.value}
                                                        >
                                                            {status.label}
                                                        </SelectItem>
                                                    ),
                                                )}
                                            </SelectContent>
                                        </Select>
                                    ) : (
                                        <Badge variant="outline">
                                            {externalOffer.status_label}
                                        </Badge>
                                    )}
                                </div>
                            ))}
                            {externalOffers.length === 0 && (
                                <p className="text-sm text-muted-foreground">
                                    Keine Fremdangebote.
                                </p>
                            )}
                        </div>
                        {canWrite && (
                            <RevealForm label="Fremdangebot">
                                <AddExternalOfferForm
                                    projectId={project.id}
                                    suppliers={suppliers}
                                />
                            </RevealForm>
                        )}
                    </>
                )}

                {canViewFinancials && openItems !== null && (
                    <>
                        <Separator
                            id="ausgangsrechnungen"
                            className="scroll-mt-16"
                        />
                        <div className="flex max-w-3xl flex-wrap items-center justify-between gap-3">
                            <Heading
                                variant="small"
                                title="Ausgangsrechnungen"
                                description="Belege dieses Projekts mit Zahlungsstand"
                            />
                            {canManageInvoices && (
                                <Button variant="outline" size="sm" asChild>
                                    <Link
                                        href={`/outgoing-invoices/create?project=${project.id}`}
                                    >
                                        <Plus className="size-4" />
                                        Neu erfassen
                                    </Link>
                                </Button>
                            )}
                        </div>
                        <div className="grid max-w-3xl gap-2">
                            {openItems.map((row) => (
                                <div
                                    key={row.id}
                                    className="flex items-center gap-1"
                                >
                                    <Link
                                        href={`/outgoing-invoices/${row.id}`}
                                        className="flex min-w-0 flex-1 flex-wrap items-center gap-x-4 gap-y-1 rounded-lg border border-sidebar-border/70 p-3 text-sm hover:bg-accent/50 dark:border-sidebar-border"
                                    >
                                        <span className="font-medium">
                                            {row.number}
                                        </span>
                                        <Badge variant="outline">
                                            {row.doc_type_label}
                                        </Badge>
                                        <span className="flex-1" />
                                        <span className="whitespace-nowrap">
                                            {formatEUR(row.gross_effective)}
                                        </span>
                                        <span className="whitespace-nowrap text-muted-foreground">
                                            fällig: {formatEUR(row.due_now)}
                                        </span>
                                        <Badge variant="secondary">
                                            {row.status_label}
                                        </Badge>
                                    </Link>
                                    {canManageInvoices && (
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            aria-label={`Rechnung ${row.number} vom Projekt lösen`}
                                            title="Zuordnung entfernen"
                                            onClick={() =>
                                                router.delete(
                                                    `/projects/${project.id}/invoices`,
                                                    {
                                                        data: {
                                                            type: 'outgoing',
                                                            invoice_id: row.id,
                                                        },
                                                        preserveScroll: true,
                                                    },
                                                )
                                            }
                                        >
                                            <Unlink className="size-4" />
                                        </Button>
                                    )}
                                </div>
                            ))}
                            {openItems.length === 0 && (
                                <p className="text-sm text-muted-foreground">
                                    Noch keine Rechnungen.
                                </p>
                            )}
                            {canManageInvoices &&
                                assignableOutgoing.length > 0 && (
                                    <RevealForm
                                        label="Bestehende Rechnung zuordnen"
                                        icon="link"
                                    >
                                        <AssignInvoiceForm
                                            projectId={project.id}
                                            type="outgoing"
                                            options={assignableOutgoing}
                                            placeholder="Bestehende Rechnung wählen"
                                        />
                                    </RevealForm>
                                )}
                        </div>
                    </>
                )}

                {canViewFinancials && incomingInvoices !== null && (
                    <>
                        <Separator
                            id="eingangsrechnungen"
                            className="scroll-mt-16"
                        />
                        <div className="flex max-w-3xl flex-wrap items-center justify-between gap-3">
                            <Heading
                                variant="small"
                                title="Eingangsrechnungen"
                                description="Kosten dieses Projekts"
                            />
                            {canManageInvoices && (
                                <Button variant="outline" size="sm" asChild>
                                    <Link
                                        href={`/incoming-invoices/create?project=${project.id}`}
                                    >
                                        <Plus className="size-4" />
                                        Neu erfassen
                                    </Link>
                                </Button>
                            )}
                        </div>
                        <div className="grid max-w-3xl gap-2">
                            {incomingInvoices.map((row) => (
                                <div
                                    key={row.id}
                                    className="flex items-center gap-1"
                                >
                                    <Link
                                        href={`/incoming-invoices/${row.id}/edit`}
                                        className="flex min-w-0 flex-1 flex-wrap items-center gap-x-4 gap-y-1 rounded-lg border border-sidebar-border/70 p-3 text-sm hover:bg-accent/50 dark:border-sidebar-border"
                                    >
                                        <span className="font-medium">
                                            {row.supplier}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {row.supplier_invoice_no}
                                        </span>
                                        <span className="flex-1" />
                                        <span className="whitespace-nowrap">
                                            {formatEUR(row.gross)}
                                        </span>
                                        <Badge variant="secondary">
                                            {row.payment_status_label}
                                        </Badge>
                                    </Link>
                                    {canManageInvoices && (
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            aria-label={`Eingangsrechnung ${row.supplier_invoice_no ?? row.id} vom Projekt lösen`}
                                            title="Zuordnung entfernen"
                                            onClick={() =>
                                                router.delete(
                                                    `/projects/${project.id}/invoices`,
                                                    {
                                                        data: {
                                                            type: 'incoming',
                                                            invoice_id: row.id,
                                                        },
                                                        preserveScroll: true,
                                                    },
                                                )
                                            }
                                        >
                                            <Unlink className="size-4" />
                                        </Button>
                                    )}
                                </div>
                            ))}
                            {incomingInvoices.length === 0 && (
                                <p className="text-sm text-muted-foreground">
                                    Noch keine Eingangsrechnungen.
                                </p>
                            )}
                            {canManageInvoices &&
                                assignableIncoming.length > 0 && (
                                    <RevealForm
                                        label="Bestehende Rechnung zuordnen"
                                        icon="link"
                                    >
                                        <AssignInvoiceForm
                                            projectId={project.id}
                                            type="incoming"
                                            options={assignableIncoming}
                                            placeholder="Bestehende Eingangsrechnung wählen"
                                        />
                                    </RevealForm>
                                )}
                        </div>
                    </>
                )}

                {mails !== null && (
                    <>
                        <Separator id="emails" className="scroll-mt-16" />
                        <PartnerMails
                            mails={mails}
                            description="Dem Projekt zugeordnete E-Mails aus dem Firmenpostfach. Zuordnen und Ändern auf der Startseite."
                            showSender
                            separator={false}
                        />
                    </>
                )}

                <Separator id="dateien" className="scroll-mt-16" />

                <DocumentsSection
                    documentableType="project"
                    documentableId={project.id}
                    documents={documents}
                    canWrite={canWrite}
                    canUpload={canAttach}
                    defaultCategory="plan"
                    photoGallery
                />

                <Separator id="notizen" className="scroll-mt-16" />

                {/* Notizen (M7) */}
                <NotesSection projectId={project.id} notes={projectNotes} />
            </div>
        </>
    );
}

type SectionLink = { id: string; label: string; count: number };

/**
 * Sprungleiste: Die Projektseite ist lang — hier sieht man auf einen
 * Blick, wo etwas liegt (Anzahl je Abschnitt), und springt direkt hin.
 * Bleibt beim Scrollen oben stehen.
 */
function SectionNav({ sections }: { sections: SectionLink[] }) {
    return (
        <nav
            aria-label="Abschnitte"
            className="sticky top-0 z-10 -mx-4 flex gap-2 overflow-x-auto bg-background/95 px-4 py-2 backdrop-blur"
        >
            {sections.map((section) => (
                <button
                    key={section.id}
                    type="button"
                    className="flex shrink-0 items-center gap-1.5 rounded-full border border-sidebar-border/70 px-3 py-1.5 text-sm hover:bg-muted dark:border-sidebar-border"
                    onClick={() =>
                        document.getElementById(section.id)?.scrollIntoView({
                            behavior: 'smooth',
                            block: 'start',
                        })
                    }
                >
                    {section.label}
                    {section.count > 0 && (
                        <span className="rounded-full bg-muted px-1.5 text-xs text-muted-foreground tabular-nums">
                            {section.count}
                        </span>
                    )}
                </button>
            ))}
        </nav>
    );
}

function FigureTile({
    label,
    value,
    hint,
    negative = false,
}: {
    label: string;
    value: string;
    hint?: string;
    negative?: boolean;
}) {
    return (
        <div className="min-w-40 rounded-lg border border-sidebar-border/70 px-4 py-2 dark:border-sidebar-border">
            <div className="text-xs text-muted-foreground">{label}</div>
            <div
                className={`text-lg font-semibold ${negative ? 'text-red-600 dark:text-red-400' : ''}`}
            >
                {value}
            </div>
            {hint && (
                <div className="text-xs text-amber-600 dark:text-amber-400">
                    {hint}
                </div>
            )}
        </div>
    );
}

function Fact({ label, value }: { label: string; value: string | null }) {
    return (
        <div className="flex justify-between gap-2 border-b border-dashed border-sidebar-border/50 py-1">
            <span className="text-muted-foreground">{label}</span>
            <span>{value ?? '—'}</span>
        </div>
    );
}

function AddAppointmentForm({ projectId }: { projectId: number }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        label: '',
        on_date: '',
    });

    return (
        <form
            className="flex max-w-xl items-end gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                post(`/projects/${projectId}/appointments`, {
                    preserveScroll: true,
                    onSuccess: () => reset(),
                });
            }}
        >
            <div className="grid flex-1 gap-2">
                <Label htmlFor="appointment-label">Termin</Label>
                <Input
                    id="appointment-label"
                    value={data.label}
                    onChange={(e) => setData('label', e.target.value)}
                    placeholder="z. B. Abnahme"
                    required
                />
                <InputError message={errors.label ?? errors.on_date} />
            </div>
            <div className="grid gap-2">
                <Label htmlFor="appointment-date">Datum</Label>
                <Input
                    id="appointment-date"
                    type="date"
                    value={data.on_date}
                    onChange={(e) => setData('on_date', e.target.value)}
                    required
                />
            </div>
            <Button type="submit" disabled={processing}>
                Hinzufügen
            </Button>
        </form>
    );
}

function AddChangeOrderForm({
    projectId,
    showAmount,
}: {
    projectId: number;
    showAmount: boolean;
}) {
    const { data, setData, post, processing, errors, reset } = useForm({
        title: '',
        amount_net: '',
        status: 'requested',
    });

    return (
        <form
            className="flex max-w-xl items-end gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                post(`/projects/${projectId}/change-orders`, {
                    preserveScroll: true,
                    onSuccess: () => reset(),
                });
            }}
        >
            <div className="grid flex-1 gap-2">
                <Label htmlFor="change-order-title">Neuer Nachtrag</Label>
                <Input
                    id="change-order-title"
                    value={data.title}
                    onChange={(e) => setData('title', e.target.value)}
                    required
                />
                <InputError message={errors.title ?? errors.amount_net} />
            </div>
            {showAmount && (
                <div className="grid w-36 gap-2">
                    <Label htmlFor="change-order-amount">Netto (€)</Label>
                    <Input
                        id="change-order-amount"
                        type="number"
                        step="0.01"
                        min={0}
                        value={data.amount_net}
                        onChange={(e) => setData('amount_net', e.target.value)}
                    />
                </div>
            )}
            <Button type="submit" disabled={processing}>
                Hinzufügen
            </Button>
        </form>
    );
}

function AddExternalOfferForm({
    projectId,
    suppliers,
}: {
    projectId: number;
    suppliers: { id: number; name: string }[];
}) {
    const { data, setData, post, processing, errors, reset, transform } =
        useForm({
            supplier_id: '',
            title: '',
            amount_net: '',
            received_on: '',
        });

    return (
        <form
            className="flex max-w-xl flex-wrap items-end gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                transform((values) => ({
                    ...values,
                    supplier_id: values.supplier_id
                        ? Number(values.supplier_id)
                        : null,
                }));
                post(`/projects/${projectId}/external-offers`, {
                    preserveScroll: true,
                    onSuccess: () => reset(),
                });
            }}
        >
            <div className="grid flex-1 gap-2">
                <Label htmlFor="external-offer-title">Neues Fremdangebot</Label>
                <Input
                    id="external-offer-title"
                    value={data.title}
                    onChange={(e) => setData('title', e.target.value)}
                    required
                />
                <InputError
                    message={
                        errors.title ?? errors.supplier_id ?? errors.amount_net
                    }
                />
            </div>
            <div className="grid w-48 gap-2">
                <Label>Lieferant</Label>
                <Select
                    value={data.supplier_id}
                    onValueChange={(value) => setData('supplier_id', value)}
                >
                    <SelectTrigger aria-label="Lieferant">
                        <SelectValue placeholder="Wählen" />
                    </SelectTrigger>
                    <SelectContent>
                        {suppliers.map((supplier) => (
                            <SelectItem
                                key={supplier.id}
                                value={String(supplier.id)}
                            >
                                {supplier.name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </div>
            <div className="grid w-32 gap-2">
                <Label htmlFor="external-offer-amount">Netto (€)</Label>
                <Input
                    id="external-offer-amount"
                    type="number"
                    step="0.01"
                    min={0}
                    value={data.amount_net}
                    onChange={(e) => setData('amount_net', e.target.value)}
                />
            </div>
            <Button type="submit" disabled={processing}>
                Hinzufügen
            </Button>
        </form>
    );
}

/**
 * Bestehende (noch unzugeordnete) Rechnung diesem Projekt zuordnen —
 * die Projektzahlen rechnen sich daraus automatisch neu.
 */
function AssignInvoiceForm({
    projectId,
    type,
    options,
    placeholder,
}: {
    projectId: number;
    type: 'incoming' | 'outgoing';
    options: { id: number; label: string }[];
    placeholder: string;
}) {
    const [selected, setSelected] = useState('');

    if (options.length === 0) {
        return null;
    }

    return (
        <div className="flex items-center gap-2">
            <Select value={selected} onValueChange={setSelected}>
                <SelectTrigger className="flex-1" aria-label={placeholder}>
                    <SelectValue placeholder={placeholder} />
                </SelectTrigger>
                <SelectContent>
                    {options.map((option) => (
                        <SelectItem key={option.id} value={String(option.id)}>
                            {option.label}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            <Button
                type="button"
                variant="outline"
                disabled={!selected}
                onClick={() => {
                    router.post(
                        `/projects/${projectId}/invoices`,
                        { type, invoice_id: Number(selected) },
                        {
                            preserveScroll: true,
                            onSuccess: () => setSelected(''),
                        },
                    );
                }}
            >
                <Link2 className="size-4" />
                Zuordnen
            </Button>
        </div>
    );
}

ProjectsShow.layout = ({ project }: Props) => ({
    breadcrumbs: [
        { title: 'Projekte', href: '/projects' },
        { title: project.title, href: `/projects/${project.id}` },
    ],
});

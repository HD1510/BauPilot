import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';

export type PartnerOption = {
    key: string;
    kind: 'project' | 'customer' | 'supplier';
    name: string;
    // Bei Projekten: der Kunde (und „abgeschlossen").
    detail?: string | null;
    customer_id?: number;
};

type AssignableMessage = {
    id: number;
    from_name: string | null;
    from_email: string | null;
    customer: { id: number; name: string } | null;
    supplier: { id: number; name: string } | null;
    project: { id: number; title: string } | null;
};

const MAX_SHOWN = 30;

const kindLabels: Record<PartnerOption['kind'], string> = {
    project: 'Projekt',
    customer: 'Kunde',
    supplier: 'Lieferant',
};

/**
 * E-Mail von Hand zuordnen – einem Projekt, einem Kunden oder einem
 * Lieferanten. BauPilot merkt sich den Absender (Kunde/Lieferant) bzw.
 * den Gesprächsverlauf (Projekt): das nächste Mal geht es von selbst.
 */
export function AssignPartnerDialog({
    message,
    partners,
    onClose,
}: {
    message: AssignableMessage | null;
    partners: PartnerOption[] | undefined;
    onClose: () => void;
}) {
    const open = message !== null;
    const missing = partners === undefined;

    // Die Auswahlliste kommt erst, wenn der Dialog sie braucht.
    useEffect(() => {
        if (open && missing) {
            router.reload({ only: ['partners'] });
        }
    }, [open, missing]);

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="sm:max-w-md">
                {message && (
                    <AssignForm
                        key={message.id}
                        message={message}
                        partners={partners}
                        onClose={onClose}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

function AssignForm({
    message,
    partners,
    onClose,
}: {
    message: AssignableMessage;
    partners: PartnerOption[] | undefined;
    onClose: () => void;
}) {
    const [query, setQuery] = useState('');
    const [saving, setSaving] = useState(false);
    const partner = message.customer ?? message.supplier;
    const needle = query.trim().toLowerCase();
    const customerId = message.customer?.id;

    // Die Projekte des zugeordneten Kunden stehen ganz oben.
    const matches = (partners ?? [])
        .filter((option) =>
            `${option.name} ${option.detail ?? ''}`
                .toLowerCase()
                .includes(needle),
        )
        .map((option, index) => ({
            option,
            rank:
                option.kind === 'project' &&
                customerId !== undefined &&
                option.customer_id === customerId
                    ? -1
                    : index,
        }))
        .sort((a, b) => a.rank - b.rank)
        .map((entry) => entry.option);

    const save = (data: { partner?: string | null; project?: number | null }) =>
        router.patch(`/inbox/${message.id}`, data, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            onSuccess: onClose,
        });

    const choose = (option: PartnerOption) =>
        save(
            option.kind === 'project'
                ? { project: Number(option.key.split(':')[1]) }
                : { partner: option.key },
        );

    return (
        <>
            <DialogHeader>
                <DialogTitle>E-Mail zuordnen</DialogTitle>
                <DialogDescription>
                    Zu welchem Projekt, Kunden oder Lieferanten gehört die
                    E-Mail von{' '}
                    {message.from_name ?? message.from_email ?? 'unbekannt'}?
                    Bei einem Projekt folgt der ganze Gesprächsverlauf, bei
                    Kunde oder Lieferant merkt sich BauPilot den Absender.
                </DialogDescription>
            </DialogHeader>

            <Input
                autoFocus
                type="search"
                placeholder="Projekt, Kunde oder Lieferant suchen …"
                aria-label="Projekt, Kunde oder Lieferant suchen"
                value={query}
                onChange={(event) => setQuery(event.target.value)}
            />

            <ul className="max-h-64 divide-y divide-sidebar-border/70 overflow-y-auto rounded-lg border border-sidebar-border/70 dark:divide-sidebar-border dark:border-sidebar-border">
                {matches.slice(0, MAX_SHOWN).map((option) => (
                    <li key={option.key}>
                        <button
                            type="button"
                            disabled={saving}
                            onClick={() => choose(option)}
                            className="flex w-full items-center justify-between gap-3 px-3 py-2.5 text-left text-sm hover:bg-accent disabled:opacity-50"
                        >
                            <span className="min-w-0 break-words">
                                {option.name}
                                {option.detail && (
                                    <span className="block text-xs text-muted-foreground">
                                        {option.detail}
                                    </span>
                                )}
                            </span>
                            <Badge
                                variant={
                                    option.kind === 'project'
                                        ? 'secondary'
                                        : 'outline'
                                }
                            >
                                {kindLabels[option.kind]}
                            </Badge>
                        </button>
                    </li>
                ))}
                {partners === undefined && (
                    <li className="px-3 py-2.5 text-sm text-muted-foreground">
                        Liste wird geladen …
                    </li>
                )}
                {partners !== undefined && matches.length === 0 && (
                    <li className="px-3 py-2.5 text-sm text-muted-foreground">
                        Nichts gefunden. Neue Projekte, Kunden und Lieferanten
                        legen Sie in den jeweiligen Listen an.
                    </li>
                )}
            </ul>
            {matches.length > MAX_SHOWN && (
                <p className="text-xs text-muted-foreground">
                    {matches.length - MAX_SHOWN} weitere – bitte genauer suchen.
                </p>
            )}

            <DialogFooter className="gap-2 sm:justify-between">
                <div className="flex flex-col items-start gap-1">
                    {message.project && (
                        <Button
                            variant="ghost"
                            size="sm"
                            className="h-auto min-h-8 text-left whitespace-normal text-destructive hover:text-destructive"
                            disabled={saving}
                            onClick={() => save({ project: null })}
                        >
                            Projekt „{message.project.title}“ lösen
                        </Button>
                    )}
                    {partner && (
                        <Button
                            variant="ghost"
                            size="sm"
                            className="h-auto min-h-8 text-left whitespace-normal text-destructive hover:text-destructive"
                            disabled={saving}
                            onClick={() => save({ partner: null })}
                        >
                            Zuordnung zu {partner.name} lösen
                        </Button>
                    )}
                </div>
                <Button variant="outline" onClick={onClose}>
                    Abbrechen
                </Button>
            </DialogFooter>
        </>
    );
}

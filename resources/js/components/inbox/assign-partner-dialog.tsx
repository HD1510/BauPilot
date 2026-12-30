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
    kind: 'customer' | 'supplier';
    name: string;
};

type AssignableMessage = {
    id: number;
    from_name: string | null;
    from_email: string | null;
    customer: { id: number; name: string } | null;
    supplier: { id: number; name: string } | null;
};

const MAX_SHOWN = 30;

/**
 * E-Mail von Hand einem Kunden oder Lieferanten zuordnen. BauPilot
 * merkt sich dabei den Absender – das nächste Mal geht es von selbst.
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
    const current = message.customer ?? message.supplier;
    const needle = query.trim().toLowerCase();
    const matches = (partners ?? []).filter((partner) =>
        partner.name.toLowerCase().includes(needle),
    );

    const save = (partner: string | null) =>
        router.patch(
            `/inbox/${message.id}`,
            { partner },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: onClose,
            },
        );

    return (
        <>
            <DialogHeader>
                <DialogTitle>E-Mail zuordnen</DialogTitle>
                <DialogDescription>
                    {message.from_email
                        ? `Zu wem gehört ${message.from_name ?? message.from_email}? BauPilot merkt sich die Adresse ${message.from_email} und ordnet künftige E-Mails von dort selbst zu.`
                        : 'Zu welchem Kunden oder Lieferanten gehört diese E-Mail?'}
                </DialogDescription>
            </DialogHeader>

            <Input
                autoFocus
                type="search"
                placeholder="Kunde oder Lieferant suchen …"
                aria-label="Kunde oder Lieferant suchen"
                value={query}
                onChange={(event) => setQuery(event.target.value)}
            />

            <ul className="max-h-64 divide-y divide-sidebar-border/70 overflow-y-auto rounded-lg border border-sidebar-border/70 dark:divide-sidebar-border dark:border-sidebar-border">
                {matches.slice(0, MAX_SHOWN).map((partner) => (
                    <li key={partner.key}>
                        <button
                            type="button"
                            disabled={saving}
                            onClick={() => save(partner.key)}
                            className="flex w-full items-center justify-between gap-3 px-3 py-2.5 text-left text-sm hover:bg-accent disabled:opacity-50"
                        >
                            <span className="min-w-0 break-words">
                                {partner.name}
                            </span>
                            <Badge variant="outline">
                                {partner.kind === 'customer'
                                    ? 'Kunde'
                                    : 'Lieferant'}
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
                        Nichts gefunden. Neue Kunden und Lieferanten legen Sie
                        in den Stammdaten an.
                    </li>
                )}
            </ul>
            {matches.length > MAX_SHOWN && (
                <p className="text-xs text-muted-foreground">
                    {matches.length - MAX_SHOWN} weitere – bitte genauer suchen.
                </p>
            )}

            <DialogFooter className="gap-2 sm:justify-between">
                {current ? (
                    <Button
                        variant="ghost"
                        className="text-destructive hover:text-destructive"
                        disabled={saving}
                        onClick={() => save(null)}
                    >
                        Zuordnung zu {current.name} lösen
                    </Button>
                ) : (
                    <span />
                )}
                <Button variant="outline" onClick={onClose}>
                    Abbrechen
                </Button>
            </DialogFooter>
        </>
    );
}

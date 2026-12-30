import { Head, router, useForm } from '@inertiajs/react';
import { Archive, ArchiveRestore, Trash2 } from 'lucide-react';
import { confirmDelete } from '@/lib/confirm-delete';
import Heading from '@/components/heading';
import { PartnerMails } from '@/components/inbox/partner-mails';
import type { PartnerMail } from '@/components/inbox/partner-mails';
import InputError from '@/components/input-error';
import { CustomerForm } from '@/components/master-data/customer-form';
import type { CustomerFormValues } from '@/components/master-data/customer-form';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Separator } from '@/components/ui/separator';

type Contact = {
    id: number;
    name: string;
    phone: string | null;
    email: string | null;
};

type Props = {
    customer: CustomerFormValues & { id: number; archived: boolean };
    contacts: Contact[];
    canWrite: boolean;
    // null: keine Berechtigung für den Posteingang (Rolle Baustelle).
    mails: PartnerMail[] | null;
};

export default function CustomersEdit({
    customer,
    contacts,
    canWrite,
    mails,
}: Props) {
    return (
        <>
            <Head title={`Kunde: ${customer.name}`} />
            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Heading
                        title={customer.name}
                        description="Adresse, Kontaktdaten und Ansprechpartner"
                    />
                    {canWrite && (
                        <div className="flex gap-2">
                            {customer.archived ? (
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        router.patch(
                                            `/customers/${customer.id}/restore`,
                                        )
                                    }
                                >
                                    <ArchiveRestore className="size-4" />
                                    Wieder aktivieren
                                </Button>
                            ) : (
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        router.patch(
                                            `/customers/${customer.id}/archive`,
                                        )
                                    }
                                >
                                    <Archive className="size-4" />
                                    Archivieren
                                </Button>
                            )}
                            <Button
                                variant="outline"
                                onClick={() => {
                                    if (
                                        confirm(
                                            `Kunde „${customer.name}“ wirklich endgültig löschen?`,
                                        )
                                    ) {
                                        router.delete(
                                            `/customers/${customer.id}`,
                                        );
                                    }
                                }}
                            >
                                <Trash2 className="size-4" />
                                Löschen
                            </Button>
                        </div>
                    )}
                </div>

                {customer.archived && (
                    <Badge variant="secondary" className="w-fit">
                        Dieser Kunde ist archiviert.
                    </Badge>
                )}

                <CustomerForm
                    action={`/customers/${customer.id}`}
                    method="patch"
                    customer={customer}
                    submitLabel="Änderungen speichern"
                    disabled={!canWrite || customer.archived}
                />

                <Separator />

                <Heading
                    variant="small"
                    title="Ansprechpartner"
                    description="Kontaktpersonen dieses Kunden"
                />

                <div className="grid max-w-xl gap-2">
                    {contacts.map((contact) => (
                        <div
                            key={contact.id}
                            className="flex items-center gap-3 rounded-lg border border-sidebar-border/70 p-3 dark:border-sidebar-border"
                        >
                            <div className="flex-1">
                                <div className="font-medium">
                                    {contact.name}
                                </div>
                                <div className="text-sm text-muted-foreground">
                                    {[contact.phone, contact.email]
                                        .filter(Boolean)
                                        .join(' · ') || '—'}
                                </div>
                            </div>
                            {canWrite && (
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    aria-label={`${contact.name} entfernen`}
                                    onClick={() =>
                                        confirmDelete(
                                            `/customers/${customer.id}/contacts/${contact.id}`,
                                            `Kontakt „${contact.name}“ wirklich entfernen?`,
                                        )
                                    }
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            )}
                        </div>
                    ))}
                    {contacts.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            Noch keine Ansprechpartner.
                        </p>
                    )}
                </div>

                {canWrite && <AddContactForm customerId={customer.id} />}

                {mails !== null && <PartnerMails mails={mails} />}
            </div>
        </>
    );
}

function AddContactForm({ customerId }: { customerId: number }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        name: '',
        phone: '',
        email: '',
    });

    return (
        <form
            className="flex max-w-xl items-end gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                post(`/customers/${customerId}/contacts`, {
                    preserveScroll: true,
                    onSuccess: () => reset(),
                });
            }}
        >
            <div className="grid flex-1 gap-2">
                <Label htmlFor="contact-name">Name</Label>
                <Input
                    id="contact-name"
                    value={data.name}
                    onChange={(e) => setData('name', e.target.value)}
                    required
                />
                <InputError
                    message={errors.name ?? errors.phone ?? errors.email}
                />
            </div>
            <div className="grid flex-1 gap-2">
                <Label htmlFor="contact-phone">Telefon</Label>
                <Input
                    id="contact-phone"
                    value={data.phone}
                    onChange={(e) => setData('phone', e.target.value)}
                />
            </div>
            <div className="grid flex-1 gap-2">
                <Label htmlFor="contact-email">E-Mail</Label>
                <Input
                    id="contact-email"
                    type="email"
                    value={data.email}
                    onChange={(e) => setData('email', e.target.value)}
                />
            </div>
            <Button type="submit" disabled={processing}>
                Hinzufügen
            </Button>
        </form>
    );
}

CustomersEdit.layout = ({ customer }: Props) => ({
    breadcrumbs: [
        { title: 'Kunden', href: '/customers' },
        { title: customer.name, href: `/customers/${customer.id}/edit` },
    ],
});

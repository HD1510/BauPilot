import { Head, Link, router } from '@inertiajs/react';
import { CircleCheck, Mail, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Separator } from '@/components/ui/separator';
import { confirmDelete } from '@/lib/confirm-delete';

type Props = {
    configured: boolean;
    redirectUri: string;
    aiAvailable: boolean;
    aiSorting: boolean;
    mailbox: {
        address: string;
        shared_address: string | null;
        last_synced_at: string | null;
        last_error: string | null;
    } | null;
};

function dateTime(value: string | null): string {
    if (!value) {
        return 'noch nie';
    }

    return new Date(value).toLocaleString('de-AT', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

/**
 * Firmenpostfach (Microsoft 365) verbinden. Die Anmeldung läuft bei
 * Microsoft – BauPilot erhält nur die Erlaubnis zu lesen.
 */
export default function MailboxShow({
    configured,
    redirectUri,
    aiAvailable,
    aiSorting,
    mailbox,
}: Props) {
    const [sharedAddress, setSharedAddress] = useState(
        mailbox?.shared_address ?? '',
    );
    const [useAi, setUseAi] = useState(aiSorting);
    const [connecting, setConnecting] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const connect = () =>
        router.post(
            '/mailbox/connect',
            {
                shared_address: sharedAddress.trim() || null,
                ai_sorting: useAi,
            },
            {
                onStart: () => {
                    setConnecting(true);
                    setError(null);
                },
                onError: (errors) => {
                    setError(errors.shared_address ?? null);
                    setConnecting(false);
                },
                onFinish: () => setConnecting(false),
            },
        );

    // Mit verbundenem Postfach wird die Wahl sofort gespeichert; davor
    // gilt sie für das Verbinden.
    const chooseSorting = (value: boolean) => {
        setUseAi(value);

        if (mailbox && value !== useAi) {
            router.patch(
                '/mailbox',
                { ai_sorting: value },
                { preserveScroll: true, onError: () => setUseAi(!value) },
            );
        }
    };

    return (
        <>
            <Head title="E-Mail-Postfach" />
            <div className="flex h-full w-full max-w-2xl flex-1 flex-col gap-6 p-4">
                <Heading
                    title="E-Mail-Postfach"
                    description="Das Firmenpostfach, dessen neue E-Mails jeden Morgen auf der Startseite stehen"
                />

                {!configured && <SetupHint redirectUri={redirectUri} />}

                {mailbox && (
                    <section className="-mt-2 flex flex-col gap-3 rounded-xl border border-sidebar-border/70 p-4 dark:border-sidebar-border">
                        <div className="flex items-start gap-3">
                            {mailbox.last_error ? (
                                <TriangleAlert className="mt-0.5 size-5 shrink-0 text-amber-600" />
                            ) : (
                                <CircleCheck className="mt-0.5 size-5 shrink-0 text-emerald-600" />
                            )}
                            <div className="min-w-0">
                                <p className="font-medium break-words">
                                    Verbunden mit{' '}
                                    {mailbox.shared_address ?? mailbox.address}
                                </p>
                                {mailbox.shared_address && (
                                    <p className="text-sm break-words text-muted-foreground">
                                        Angemeldet als {mailbox.address}
                                    </p>
                                )}
                                <p className="text-sm text-muted-foreground">
                                    Zuletzt abgerufen:{' '}
                                    {dateTime(mailbox.last_synced_at)}
                                </p>
                                {mailbox.last_error && (
                                    <p className="mt-1 text-sm text-amber-700 dark:text-amber-400">
                                        {mailbox.last_error}
                                    </p>
                                )}
                            </div>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <Button asChild variant="outline">
                                <Link href="/start">Zur Startseite</Link>
                            </Button>
                            <Button
                                variant="ghost"
                                className="text-destructive hover:text-destructive"
                                onClick={() =>
                                    confirmDelete(
                                        '/mailbox',
                                        'Postfach wirklich trennen? Die abgerufenen E-Mails werden aus BauPilot entfernt, auch die den Projekten zugeordneten – in Outlook bleibt alles, wie es ist.',
                                    )
                                }
                            >
                                Postfach trennen
                            </Button>
                        </div>
                    </section>
                )}

                {(configured || mailbox) && (
                    <section className="flex flex-col gap-3">
                        <Heading
                            variant="small"
                            title="Sortierung der E-Mails"
                            description={
                                mailbox
                                    ? 'Wie neue E-Mails eingeordnet werden. Eine Änderung gilt ab dem nächsten Abruf.'
                                    : 'Wie neue E-Mails eingeordnet werden. Das lässt sich später jederzeit umstellen.'
                            }
                        />
                        <div
                            role="radiogroup"
                            aria-label="Sortierung der E-Mails"
                            className="grid gap-2"
                        >
                            <SortingOption
                                checked={useAi}
                                onSelect={() => chooseSorting(true)}
                                title="Mit KI"
                                text="Liest den Anfang jeder neuen E-Mail, ordnet sie ein, fasst sie in einem Satz zusammen und markiert, was zu tun ist. Dafür geht der Textanfang an den KI-Dienst (Anthropic)."
                                note={
                                    useAi && !aiAvailable
                                        ? 'Die KI ist am Server derzeit nicht eingerichtet (ANTHROPIC_API_KEY fehlt) – bis dahin wird nach Stichwörtern sortiert.'
                                        : null
                                }
                            />
                            <SortingOption
                                checked={!useAi}
                                onSelect={() => chooseSorting(false)}
                                title="Nur nach Stichwörtern"
                                text="Ordnet nach Wörtern in Betreff und Text ein (zum Beispiel „Rechnung“, „Mahnung“, „Anfrage“, „Termin“) und erkennt Absender aus den Kundenstammdaten. Statt einer Kurzfassung steht der Anfang der E-Mail da. Kein Inhalt verlässt den Server."
                                note={null}
                            />
                        </div>
                        <Link
                            href="/inbox/rules"
                            className="w-fit text-sm underline underline-offset-2"
                        >
                            Eigene Stichwörter und Absender festlegen
                        </Link>
                    </section>
                )}

                {configured && (
                    <section className="flex flex-col gap-3">
                        <Heading
                            variant="small"
                            title={
                                mailbox
                                    ? 'Neu verbinden'
                                    : 'Mit Microsoft verbinden'
                            }
                            description="Sie werden zu Microsoft weitergeleitet und melden sich dort mit dem Firmenkonto an. BauPilot erfährt Ihr Passwort nicht und darf E-Mails nur lesen – nicht senden, verschieben oder löschen."
                        />

                        <details className="rounded-lg border border-sidebar-border/70 p-3 text-sm dark:border-sidebar-border">
                            <summary className="cursor-pointer font-medium">
                                Ist die Firmenadresse ein geteiltes Postfach?
                            </summary>
                            <div className="mt-3 grid gap-2">
                                <p className="text-muted-foreground">
                                    Nur ausfüllen, wenn Sie sich bei der
                                    Firmenadresse nicht direkt anmelden können,
                                    sondern sie in Outlook unter Ihrem eigenen
                                    Konto mitlesen. Dann melden Sie sich gleich
                                    mit Ihrem eigenen Konto an und tragen hier
                                    die Firmenadresse ein.
                                </p>
                                <Label htmlFor="shared-address">
                                    Adresse des geteilten Postfachs
                                </Label>
                                <Input
                                    id="shared-address"
                                    type="email"
                                    placeholder="office@ihrefirma.at"
                                    value={sharedAddress}
                                    onChange={(event) =>
                                        setSharedAddress(event.target.value)
                                    }
                                />
                                {error && (
                                    <p className="text-sm text-destructive">
                                        {error}
                                    </p>
                                )}
                            </div>
                        </details>

                        <Button
                            className="h-11 w-fit"
                            onClick={connect}
                            disabled={connecting}
                        >
                            <Mail className="size-4" />
                            {mailbox
                                ? 'Erneut mit Microsoft verbinden'
                                : 'Mit Microsoft verbinden'}
                        </Button>
                    </section>
                )}

                <Separator />

                <section className="flex flex-col gap-2 text-sm text-muted-foreground">
                    <Heading variant="small" title="Was BauPilot damit macht" />
                    <ul className="list-disc space-y-1 pl-5">
                        <li>
                            Jeden Morgen um 5:30 Uhr werden die neuen E-Mails im
                            Posteingang gelesen; dazwischen jederzeit mit „Jetzt
                            abrufen“ auf der Startseite.
                        </li>
                        <li>
                            Gespeichert werden Absender, Betreff, Kategorie und
                            eine Kurzfassung bzw. der Anfang der E-Mail – für 30
                            Tage; was einem Projekt zugeordnet ist, bleibt beim
                            Projekt. Die E-Mails selbst und ihre Anhänge bleiben
                            in Outlook.
                        </li>
                        <li>
                            {useAi && aiAvailable
                                ? 'Zum Sortieren und Zusammenfassen wird der Anfang jeder neuen E-Mail an den KI-Dienst (Anthropic) übermittelt – derselbe Dienst, der auch die Belege ausliest.'
                                : 'Sortiert wird nach Stichwörtern, ohne KI: Kein E-Mail-Inhalt verlässt den Server.'}
                        </li>
                        <li>
                            Sehen können die E-Mails nur Administrator und Büro,
                            nicht die Rolle Baustelle.
                        </li>
                    </ul>
                </section>
            </div>
        </>
    );
}

function SortingOption({
    checked,
    onSelect,
    title,
    text,
    note,
}: {
    checked: boolean;
    onSelect: () => void;
    title: string;
    text: string;
    note: string | null;
}) {
    return (
        <label
            className={`flex cursor-pointer items-start gap-3 rounded-lg border p-3 text-sm transition-colors ${
                checked
                    ? 'border-primary bg-accent/50'
                    : 'border-sidebar-border/70 hover:bg-accent/30 dark:border-sidebar-border'
            }`}
        >
            <input
                type="radio"
                name="sorting"
                className="mt-1 size-4 shrink-0 accent-primary"
                checked={checked}
                onChange={onSelect}
            />
            <span className="min-w-0">
                <span className="block font-medium">{title}</span>
                <span className="block text-muted-foreground">{text}</span>
                {note && (
                    <span className="mt-1 block text-amber-700 dark:text-amber-400">
                        {note}
                    </span>
                )}
            </span>
        </label>
    );
}

function SetupHint({ redirectUri }: { redirectUri: string }) {
    return (
        <section className="-mt-2 flex flex-col gap-2 rounded-lg border border-amber-500/50 bg-amber-50 p-4 text-sm dark:bg-amber-950/30">
            <p className="font-medium">
                Die Microsoft-Anbindung ist am Server noch nicht eingerichtet.
            </p>
            <p>
                Einmalig nötig: BauPilot bei Microsoft als App eintragen
                (Microsoft Entra → App-Registrierungen) und drei Werte in der
                Server-Konfiguration (.env bzw. Forge) hinterlegen:{' '}
                <code>MICROSOFT_CLIENT_ID</code>,{' '}
                <code>MICROSOFT_CLIENT_SECRET</code> und{' '}
                <code>MICROSOFT_TENANT</code>. Die Schritte stehen in{' '}
                <code>deploy/README.md</code> unter „Firmenpostfach (Microsoft
                365)“.
            </p>
            <p>
                Umleitungs-URI für die App-Registrierung:
                <br />
                <code className="break-all">{redirectUri}</code>
            </p>
        </section>
    );
}

MailboxShow.layout = () => ({
    breadcrumbs: [
        { title: 'Startseite', href: '/start' },
        { title: 'E-Mail-Postfach', href: '/mailbox' },
    ],
});

import { useForm, usePage } from '@inertiajs/react';
import { Copy, Pencil, UserPlus } from 'lucide-react';
import { useState } from 'react';
import { Dialog } from '@/components/Dialog';
import { PageHeader, Table, Td } from '@/components/data';
import { Switch } from '@/components/Switch';
import { Badge, Button, Field, Input, Select } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';

interface UserRow {
    id: number;
    name: string;
    email: string;
    role: string;
    canRevealPii: boolean;
    active: boolean;
    twoFactor: boolean;
    tenants: string[];
    self: boolean;
}

interface Props {
    users: UserRow[];
    tenantOptions: { id: string; name: string; slug: string }[];
    roles: { value: string; label: string }[];
}

export default function UsersIndex({ users, tenantOptions, roles }: Props) {
    const { tenant, flash } = usePage().props;
    const base = `/painel/${tenant?.slug}/usuarios`;
    const [editing, setEditing] = useState<UserRow | 'new' | null>(null);
    const created = flash.result && typeof flash.result.password === 'string' ? (flash.result as { password: string; email: string }) : null;

    return (
        <AppLayout
            title="Usuários"
            header={
                <PageHeader title="Usuários" subtitle="Usuários valem para todos os tenants; o acesso a cada empresa é escolhido aqui (admin vê todas).">
                    <Button size="sm" onClick={() => setEditing('new')}>
                        <UserPlus className="size-4" /> Novo usuário
                    </Button>
                </PageHeader>
            }
        >
            {created ? (
                <div className="mx-6 mt-4 flex items-center gap-3 rounded-2xl border border-warning/40 bg-warning/10 p-4 text-sm">
                    <span>
                        Senha inicial de <b>{created.email}</b> (mostrada só agora): <code className="font-mono">{created.password}</code>
                    </span>
                    <button type="button" aria-label="Copiar senha" onClick={() => navigator.clipboard.writeText(created.password)}>
                        <Copy className="size-4" />
                    </button>
                </div>
            ) : null}
            <div className="p-4">
                <Table head={['Nome', 'E-mail', 'Perfil', 'Revela dados', '2FA', 'Empresas', 'Ativo', '']}>
                    {users.map((u) => (
                        <tr key={u.id}>
                            <Td className="font-medium">
                                {u.name} {u.self ? <Badge>você</Badge> : null}
                            </Td>
                            <Td className="text-muted">{u.email}</Td>
                            <Td>
                                <Badge tone={u.role === 'admin' ? 'accent' : 'neutral'}>{roles.find((r) => r.value === u.role)?.label ?? u.role}</Badge>
                            </Td>
                            <Td className="text-muted">{u.canRevealPii ? 'sim' : 'não'}</Td>
                            <Td>{u.twoFactor ? <Badge tone="success">ativo</Badge> : <Badge tone="warning">não</Badge>}</Td>
                            <Td className="text-xs text-muted">{u.role === 'admin' ? 'todas' : u.tenants.map((id) => tenantOptions.find((t) => t.id === id)?.name).filter(Boolean).join(', ') || 'nenhuma'}</Td>
                            <Td>{u.active ? <Badge tone="success">sim</Badge> : <Badge tone="danger">não</Badge>}</Td>
                            <Td className="text-right">
                                <button type="button" className="text-muted hover:text-fg" aria-label={`Editar ${u.name}`} onClick={() => setEditing(u)}>
                                    <Pencil className="size-4" />
                                </button>
                            </Td>
                        </tr>
                    ))}
                </Table>
            </div>
            {editing !== null ? <UserDialog key={editing === 'new' ? 'new' : editing.id} user={editing === 'new' ? null : editing} onClose={() => setEditing(null)} base={base} roles={roles} tenantOptions={tenantOptions} /> : null}
        </AppLayout>
    );
}

function UserDialog({ user, onClose, base, roles, tenantOptions }: { user: UserRow | null; onClose: () => void; base: string } & Omit<Props, 'users'>) {
    const form = useForm({
        name: user?.name ?? '',
        email: user?.email ?? '',
        role: user?.role ?? 'leitura',
        can_reveal_pii: user?.canRevealPii ?? false,
        active: user?.active ?? true,
        tenants: user?.tenants ?? ([] as string[]),
    });
    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };
        if (user) form.put(`${base}/${user.id}`, options);
        else form.post(base, options);
    };
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()} title={user ? 'Editar usuário' : 'Novo usuário'} description={user ? undefined : 'Uma senha inicial é gerada e mostrada uma vez. O 2FA é configurado no primeiro acesso.'}>
            <form className="space-y-4" onSubmit={submit}>
                <Field label="Nome" error={form.errors.name}>
                    <Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                </Field>
                <Field label="E-mail" error={form.errors.email}>
                    <Input type="email" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} />
                </Field>
                <Field label="Perfil" error={form.errors.role}>
                    <Select value={form.data.role} disabled={user?.self} onChange={(e) => form.setData('role', e.target.value)}>
                        {roles.map((r) => (
                            <option key={r.value} value={r.value}>
                                {r.label}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Switch checked={form.data.can_reveal_pii} onChange={(v) => form.setData('can_reveal_pii', v)} label="Pode revelar dados pessoais (com motivo e auditoria)" />
                <Switch checked={form.data.active} disabled={user?.self} onChange={(v) => form.setData('active', v)} label="Ativo" />
                {form.data.role !== 'admin' ? (
                    <Field label="Empresas" error={form.errors.tenants}>
                        <div className="space-y-1.5 rounded-2xl border border-line p-3">
                            {tenantOptions.map((t) => (
                                <label key={t.id} className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        checked={form.data.tenants.includes(t.id)}
                                        onChange={(e) => form.setData('tenants', e.target.checked ? [...form.data.tenants, t.id] : form.data.tenants.filter((id) => id !== t.id))}
                                    />
                                    {t.name}
                                </label>
                            ))}
                        </div>
                    </Field>
                ) : null}
                <div className="flex justify-end">
                    <Button type="submit" disabled={form.processing}>
                        Salvar
                    </Button>
                </div>
            </form>
        </Dialog>
    );
}

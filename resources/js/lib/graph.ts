import { BookOpen, Bot, BriefcaseBusiness, FileImage, GitBranch, type LucideIcon, MessageSquareReply, ShieldCheck, Wand2, Zap } from 'lucide-react';
import type { AgentShape } from '@/components/AgentAvatar';

/** Formato do grafo salvo pelo editor e lido pelo motor (app/Domain/Ai/Workflows/Graph.php). */
export type NodeType = 'gatilho' | 'agente' | 'condicao' | 'midia' | 'conhecimento' | 'transformar' | 'validador' | 'bitrix' | 'resposta';
export type EdgeType = 'fluxo' | 'transferencia' | 'consulta';

export interface GraphNode {
    id: string;
    type: NodeType;
    position: { x: number; y: number };
    data: Record<string, unknown>;
}

export interface GraphEdge {
    id: string;
    source: string;
    target: string;
    sourceHandle: string;
    type: EdgeType;
}

export interface Stage {
    key: string;
    label: string;
    description: string;
    color: string;
}

export interface FieldDef {
    key: string;
    label: string;
    type: string;
    description: string;
    options: string[];
    pii: boolean;
}

export interface GraphData {
    nodes: GraphNode[];
    edges: GraphEdge[];
    stages: Stage[];
    fields: FieldDef[];
    params: Record<string, unknown>;
}

export interface AgentRef {
    id: string;
    key: string;
    name: string;
    role?: string;
    shape: AgentShape;
    color: string;
    published?: boolean;
    modelLabel?: string | null;
    tools?: string[];
}

export interface Rule {
    id: string;
    campo: string;
    operador: string;
    valor?: string;
}

export const NODE_META: Record<NodeType, { label: string; icon: LucideIcon; hint: string; tint: string; errorExit: boolean }> = {
    gatilho: { label: 'Mensagem do cliente', icon: Zap, hint: 'Início de cada turno.', tint: '#f59e0b', errorExit: false },
    agente: { label: 'Agente', icon: Bot, hint: 'Um agente de IA responde, classifica a etapa e pode passar a vez.', tint: '#2f6df6', errorExit: true },
    condicao: { label: 'Condição', icon: GitBranch, hint: 'Desvia pelo estado: etapa, dados, ação do último agente.', tint: '#8b5cf6', errorExit: false },
    midia: { label: 'Mídia', icon: FileImage, hint: 'Aplica aos dados os campos lidos dos documentos enviados.', tint: '#0ea5e9', errorExit: true },
    conhecimento: { label: 'Base de conhecimento', icon: BookOpen, hint: 'Busca trechos na base e entrega aos agentes.', tint: '#14b8a6', errorExit: true },
    transformar: { label: 'Transformar', icon: Wand2, hint: 'Define etapa, dados ou uma mensagem fixa.', tint: '#ec4899', errorExit: false },
    validador: { label: 'Validador', icon: ShieldCheck, hint: 'Confere as mensagens e pede reescrita ao agente.', tint: '#16a34a', errorExit: true },
    bitrix: { label: 'Enviar ao Bitrix24', icon: BriefcaseBusiness, hint: 'Cria o contato e o deal com os dados e arquivos do cliente.', tint: '#0891b2', errorExit: false },
    resposta: { label: 'Resposta final', icon: MessageSquareReply, hint: 'Envia as mensagens ao cliente.', tint: '#0b0b0c', errorExit: false },
};

export const PALETTE: NodeType[] = ['agente', 'condicao', 'midia', 'conhecimento', 'transformar', 'validador', 'bitrix', 'resposta'];

export const EDGE_META: Record<EdgeType, { label: string; color: string; dashed: boolean }> = {
    fluxo: { label: 'Fluxo', color: 'var(--faint)', dashed: false },
    transferencia: { label: 'Passa a vez', color: '#2f6df6', dashed: false },
    consulta: { label: 'Consulta', color: '#8b5cf6', dashed: true },
};

export const CONDITION_FIELDS = [
    { value: 'etapa', label: 'Etapa do cliente' },
    { value: 'acao', label: 'Ação do último agente' },
    { value: 'agente', label: 'Agente responsável' },
    { value: 'mensagem', label: 'Mensagem do cliente' },
    { value: 'tem_midia', label: 'Enviou arquivo' },
];

export const OPERATOR_LABEL: Record<string, string> = {
    igual: 'é igual a',
    diferente: 'é diferente de',
    contem: 'contém',
    existe: 'está preenchido',
    nao_existe: 'está vazio',
    maior: 'é maior que',
    menor: 'é menor que',
    parecido: 'é o mesmo nome que',
};

export const FIELD_TYPE_LABEL: Record<string, string> = {
    texto: 'Texto',
    inteiro: 'Número inteiro',
    numero: 'Número',
    booleano: 'Sim/não',
    cpf: 'CPF',
    email: 'E-mail',
    telefone: 'Telefone',
    data: 'Data',
    opcao: 'Opção (lista)',
};

export const STAGE_COLORS = ['#4fbfa8', '#2f6df6', '#8b5cf6', '#f59e0b', '#ec4899', '#16a34a', '#ef4444', '#64748b'];

export function uid(prefix: string): string {
    return `${prefix}_${Math.random().toString(36).slice(2, 8)}`;
}

export function slug(text: string): string {
    return text
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .slice(0, 40);
}

export function rules(data: Record<string, unknown>): Rule[] {
    return Array.isArray(data.regras) ? (data.regras as Rule[]) : [];
}

export function nodeTitle(node: GraphNode, agents: AgentRef[]): string {
    if (node.type === 'agente') {
        const agent = agents.find((a) => a.id === node.data.agent_id);
        return agent?.name ?? 'Escolha um agente';
    }
    return typeof node.data.titulo === 'string' && node.data.titulo !== '' ? node.data.titulo : NODE_META[node.type].label;
}

/**
 * Planta do escritório: onde fica cada PA, a sala de reunião e o caminho entre elas. Tudo em unidades
 * da planta (largura 1200); a tela só aplica a escala.
 */
export interface Point {
    x: number;
    y: number;
}

export interface Rect extends Point {
    w: number;
    h: number;
}

export interface Desk extends Point {
    /** null = PA vaga, à espera de mais alguém na equipe. */
    personId: string | null;
    lead: boolean;
}

export interface Bay extends Rect {
    id: string;
    name: string;
    color: string;
    door: number;
    desks: Desk[];
}

export interface Plan {
    height: number;
    meeting: Rect;
    management: Bay | null;
    bays: Bay[];
    /** Área de convivência, no espaço livre ao lado da última equipe. */
    vacant: Rect | null;
    /** Caminho da PA até a porta da sala de reunião, por pessoa. */
    exits: Record<string, Point[]>;
}

export interface BayInput {
    id: string;
    name: string;
    color: string;
    lead: string | null;
    people: string[];
}

export const WIDTH = 1200;
/** Espessura das paredes; as salas encostam umas nas outras. */
export const WALL = 10;
const PAD = WALL;
const TOP = 340;
const HALL = 84;
const ROW = 150;
const AISLE = 56;
const MAIN = 700;

/** Onde a pessoa senta, em relação ao centro da mesa. */
export const SEAT = 38;

const perSideOf = (width: number) => Math.max(1, Math.floor((width / 2 - AISLE / 2 - 14) / 112));

function bay(input: BayInput, rect: Rect): Bay {
    const door = rect.x + rect.w / 2;
    const perSide = perSideOf(rect.w);
    const cell = Math.min(150, (rect.w / 2 - AISLE / 2 - 14) / perSide);
    const place = (index: number, y: number): Point => {
        // Do corredor central para fora, alternando os lados.
        const side = index % 2 === 0 ? -1 : 1;
        return {
            x: door + side * (AISLE / 2 + cell / 2 + Math.floor(index / 2) * cell),
            y,
        };
    };
    const desks: Desk[] = [];
    if (input.lead)
        desks.push({
            ...place(0, rect.y + 84),
            personId: input.lead,
            lead: true,
        });
    const first = rect.y + 84 + (input.lead ? ROW : 0);
    // Cada fileira aparece inteira: o que sobra é PA vaga.
    const slots = Math.max(1, Math.ceil(input.people.length / (perSide * 2))) * perSide * 2;
    for (let i = 0; i < slots; i++) {
        desks.push({
            ...place(i % (perSide * 2), first + Math.floor(i / (perSide * 2)) * ROW),
            personId: input.people[i] ?? null,
            lead: false,
        });
    }
    return {
        ...rect,
        id: input.id,
        name: input.name,
        color: input.color,
        door,
        desks,
    };
}

/** Sala da gerência: uma mesa no meio quando há uma pessoa só; várias, uma fileira. */
function office(input: BayInput, rect: Rect): Bay {
    const door = rect.x + rect.w / 2;
    const per = Math.max(1, Math.floor((rect.w - 20) / 140));
    const desks = input.people.map((personId, i) => {
        const row = Math.floor(i / per);
        const inRow = Math.min(per, input.people.length - row * per);
        return {
            x: door + ((i % per) - (inRow - 1) / 2) * 140,
            y: rect.y + (input.people.length > per ? 70 + row * 130 : 130),
            personId,
            lead: true,
        };
    });
    return {
        ...rect,
        id: input.id,
        name: input.name,
        color: input.color,
        door,
        desks,
    };
}

function bayHeight(input: BayInput, width: number): number {
    return 50 + ((input.lead ? 1 : 0) + Math.max(1, Math.ceil(input.people.length / (perSideOf(width) * 2)))) * ROW;
}

export function buildPlan(teams: BayInput[], managers: string[], managerColor: string): Plan {
    const meeting: Rect = {
        x: PAD,
        y: PAD,
        w: managers.length > 0 ? MAIN : WIDTH - PAD * 2,
        h: TOP - PAD,
    };
    const management =
        managers.length > 0
            ? office(
                  {
                      id: 'gerencia',
                      name: 'Gerência',
                      color: managerColor,
                      lead: null,
                      people: managers,
                  },
                  {
                      x: PAD + MAIN + WALL,
                      y: PAD,
                      w: WIDTH - PAD * 2 - MAIN - WALL,
                      h: TOP - PAD,
                  },
              )
            : null;

    const columns = teams.length > 1 ? 2 : 1;
    // Com uma equipe só, a sala dela acompanha a de reunião e ao lado fica a convivência.
    const width = columns === 2 ? (WIDTH - PAD * 2 - HALL) / 2 : MAIN;
    const bays: Bay[] = [];
    const halls: number[] = [];
    let vacant: Rect | null = null;
    let y = TOP + HALL;
    for (let i = 0; i < teams.length; i += columns) {
        const row = teams.slice(i, i + columns);
        const h = Math.max(...row.map((t) => bayHeight(t, width)));
        row.forEach((t, c) => {
            bays.push(bay(t, { x: PAD + c * (width + HALL), y, w: width, h }));
            halls.push(y - HALL / 2);
        });
        if (row.length === 1)
            vacant = {
                x: PAD + (columns === 2 ? width + HALL : MAIN + WALL),
                y,
                w: columns === 2 ? width : WIDTH - PAD * 2 - MAIN - WALL,
                h,
            };
        y += h + HALL;
    }

    const mainHall = TOP + HALL / 2;
    const exits: Record<string, Point[]> = {};
    const inside = (b: Bay, d: Desk): Point[] => {
        const seat = { x: d.x, y: d.y + SEAT };
        // Sai da cadeira para o corredor entre as fileiras, vai ao corredor central e sobe ou desce até a porta.
        const aisle = d.y + SEAT + 36;
        return [seat, { x: d.x, y: aisle }, { x: b.door, y: aisle }];
    };
    bays.forEach((b, i) => {
        for (const d of b.desks) {
            if (d.personId === null) continue;
            const path = [...inside(b, d), { x: b.door, y: halls[i] }];
            if (halls[i] !== mainHall) path.push({ x: WIDTH / 2, y: halls[i] }, { x: WIDTH / 2, y: mainHall });
            exits[d.personId] = path;
        }
    });
    if (management) for (const d of management.desks) if (d.personId !== null) exits[d.personId] = [...inside(management, d), { x: management.door, y: mainHall }];
    const door = meeting.x + meeting.w / 2;
    for (const id of Object.keys(exits)) exits[id].push({ x: door, y: mainHall }, { x: door, y: meeting.y + meeting.h - 14 });

    return {
        height: Math.max(y - HALL + PAD, TOP + PAD),
        meeting,
        management,
        bays,
        vacant,
        exits,
    };
}

export const CHAIRS = 8;

export function table(meeting: Rect): {
    center: Point;
    rx: number;
    ry: number;
} {
    return {
        center: {
            x: meeting.x + meeting.w / 2,
            y: meeting.y + meeting.h / 2 + 14,
        },
        rx: Math.min(200, 110 + meeting.w / 8),
        ry: 54,
    };
}

/** Lugar de cada participante entre as cadeiras: espalhados em volta da mesa, com quem conduz na ponta esquerda. */
export function slot(index: number, total: number): number {
    return Math.round((index * Math.max(CHAIRS, total)) / Math.max(total, 1));
}

/** Cadeira `n` de `count`, da ponta esquerda em sentido horário. */
export function seat(meeting: Rect, n: number, count: number): { point: Point; angle: number } {
    const { center, rx, ry } = table(meeting);
    const angle = Math.PI + (n * 2 * Math.PI) / count;
    return {
        point: {
            x: center.x + Math.cos(angle) * (rx + 32),
            y: center.y + Math.sin(angle) * (ry + 38),
        },
        angle,
    };
}

export function chair(meeting: Rect, index: number, total: number): { point: Point; angle: number } {
    return seat(meeting, slot(index, total), Math.max(CHAIRS, total));
}

/** Da porta até a cadeira, contornando a mesa pelo lado mais curto. */
export function chairPath(meeting: Rect, index: number, total: number): Point[] {
    const { center, rx, ry } = table(meeting);
    const { point, angle } = chair(meeting, index, total);
    const door = Math.PI / 2;
    let delta = (angle - door) % (2 * Math.PI);
    if (delta > Math.PI) delta -= 2 * Math.PI;
    const steps = Math.max(1, Math.ceil(Math.abs(delta) / (Math.PI / 10)));
    const ring: Point[] = [];
    for (let i = 0; i <= steps; i++) {
        const a = door + (delta * i) / steps;
        ring.push({
            x: center.x + Math.cos(a) * (rx + 66),
            y: center.y + Math.sin(a) * (ry + 70),
        });
    }
    return [...ring, point];
}

export function length(path: Point[]): number {
    let total = 0;
    for (let i = 1; i < path.length; i++) total += Math.hypot(path[i].x - path[i - 1].x, path[i].y - path[i - 1].y);
    return total;
}

/** Ponto a `s` unidades do começo do caminho. */
export function at(path: Point[], s: number): Point {
    let left = s;
    for (let i = 1; i < path.length; i++) {
        const d = Math.hypot(path[i].x - path[i - 1].x, path[i].y - path[i - 1].y);
        if (left <= d && d > 0)
            return {
                x: path[i - 1].x + ((path[i].x - path[i - 1].x) * left) / d,
                y: path[i - 1].y + ((path[i].y - path[i - 1].y) * left) / d,
            };
        left -= d;
    }
    return path[path.length - 1];
}

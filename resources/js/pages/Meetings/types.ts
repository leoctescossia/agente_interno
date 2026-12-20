export interface Entry {
    id: string;
    kind: string;
    from: string | null;
    to: string | null;
    topic: string | null;
    text: string;
    at: string;
}

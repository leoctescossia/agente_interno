/** Markdown simples das atas: títulos, listas e negrito, sempre como texto (nunca HTML do modelo). */
function inline(text: string): React.ReactNode[] {
    return text.split(/(\*\*[^*]+\*\*)/g).map((part, i) => (part.startsWith('**') && part.endsWith('**') && part.length > 4 ? <strong key={i}>{part.slice(2, -2)}</strong> : part));
}

export function Markdown({ children }: { children: string }) {
    const blocks: React.ReactNode[] = [];
    let list: string[] = [];
    const flush = () => {
        if (list.length === 0) return;
        const items = list;
        list = [];
        blocks.push(
            <ul key={blocks.length} className="list-disc space-y-1 pl-5">
                {items.map((item, i) => (
                    <li key={i}>{inline(item)}</li>
                ))}
            </ul>,
        );
    };
    for (const line of children.split('\n')) {
        const item = line.match(/^\s*(?:[-*•]|\d+[.)])\s+(.*)$/);
        if (item) {
            list.push(item[1]);
            continue;
        }
        flush();
        const title = line.match(/^#{1,6}\s+(.*)$/);
        if (title) blocks.push(<h4 key={blocks.length} className="pt-2 text-sm font-semibold first:pt-0">{inline(title[1])}</h4>);
        else if (line.trim() !== '') blocks.push(<p key={blocks.length}>{inline(line)}</p>);
    }
    flush();
    return <div className="space-y-2 text-sm leading-relaxed">{blocks}</div>;
}

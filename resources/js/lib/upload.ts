/** Limite dos anexos de conversa, igual a `ane.media.max_upload_bytes`. */
const MAX_ATTACHMENT_MB = 50;

/** Mensagem para um anexo grande demais, ou null se ele pode ser enviado. */
export function attachmentProblem(file: File | null): string | null {
    if (!file || file.size <= MAX_ATTACHMENT_MB * 1024 * 1024) return null;
    const size = (file.size / 1024 / 1024).toLocaleString('pt-BR', { maximumFractionDigits: 1 });
    return `O arquivo tem ${size} MB, e o limite é ${MAX_ATTACHMENT_MB} MB. Envie um arquivo menor.`;
}

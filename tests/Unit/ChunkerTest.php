<?php

use App\Domain\Knowledge\Chunker;

it('divide por parágrafos com limite, sobreposição e contexto de título e seção', function () {
    config(['ane.knowledge.chunk_chars' => 300, 'ane.knowledge.overlap_chars' => 60]);
    $text = "# Cobrança\n\n".str_repeat('A cobrança acontece todo mês na mesma data. ', 5)."\n\n".str_repeat('O pagamento pode ser por boleto ou Pix. ', 5)."\n\n## Cancelamento\n\nPara cancelar, fale com o atendimento.";

    $chunks = (new Chunker)->split('Perguntas frequentes', $text);

    expect(count($chunks))->toBeGreaterThanOrEqual(3)
        ->and($chunks[0]['content'])->toStartWith("Perguntas frequentes — Cobrança\n\n")
        ->and(end($chunks)['heading'])->toBe('Cancelamento')
        ->and(end($chunks)['content'])->toContain('Para cancelar');
    foreach ($chunks as $chunk) {
        expect(mb_strlen($chunk['content']))->toBeLessThan(300 + 120);
    }
    // sobreposição: o início de um trecho repete o fim do anterior
    expect($chunks[1]['content'])->toContain('mesma data');
});

it('quebra parágrafo gigante por frases', function () {
    config(['ane.knowledge.chunk_chars' => 200]);
    $chunks = (new Chunker)->split('T', str_repeat('Frase curta de exemplo. ', 40));

    expect(count($chunks))->toBeGreaterThan(3);
});

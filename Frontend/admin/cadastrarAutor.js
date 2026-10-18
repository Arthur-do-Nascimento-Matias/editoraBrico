/* Apenas melhorias visuais. O PHP valida nome, imagem, CSRF e permissões. */
(() => {
    const nomeInput = document.getElementById('nome');
    const slugInput = document.getElementById('slug-exibicao');
    const nomePreview = document.getElementById('nome-previa');
    const iniciaisPreview = document.getElementById('iniciais-previa');
    const fotoInput = document.getElementById('foto');
    const fotoPreview = document.getElementById('foto-previa');
    const fotoVazia = document.getElementById('foto-vazia');
    const nomeArquivo = document.getElementById('nome-arquivo');

    let urlFoto = null;

    function gerarSlug(nome) {
        return nome.trim().normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '') || 'autor';
    }

    function atualizarNome() {
        const nome = nomeInput?.value.trim() || '';
        if (slugInput) slugInput.value = gerarSlug(nome);
        if (nomePreview) nomePreview.textContent = nome || 'nome do autor';
        if (iniciaisPreview) {
            const partes = nome.split(/\s+/).filter(Boolean);
            iniciaisPreview.textContent = partes.length ? partes.slice(0, 2).map(p => p[0]).join('').toUpperCase() : 'b.';
        }
    }

    function atualizarFoto() {
        if (urlFoto) {
            URL.revokeObjectURL(urlFoto);
            urlFoto = null;
        }
        const foto = fotoInput?.files?.[0];
        if (foto && foto.type.startsWith('image/') && foto.size <= 5 * 1024 * 1024) {
            urlFoto = URL.createObjectURL(foto);
            fotoPreview.src = urlFoto;
            fotoPreview.hidden = false;
            fotoVazia.hidden = true;
            if (nomeArquivo) nomeArquivo.textContent = foto.name;
        } else {
            if (fotoPreview) {
                fotoPreview.removeAttribute('src');
                fotoPreview.hidden = true;
            }
            if (fotoVazia) fotoVazia.hidden = false;
            if (nomeArquivo) nomeArquivo.textContent = foto ? 'Arquivo inválido ou maior que 5 MB' : 'JPG, PNG ou WEBP · até 5 MB';
        }
    }

    nomeInput?.addEventListener('input', atualizarNome);
    fotoInput?.addEventListener('change', atualizarFoto);
    window.addEventListener('pagehide', () => { if (urlFoto) URL.revokeObjectURL(urlFoto); });
    atualizarNome();
})();

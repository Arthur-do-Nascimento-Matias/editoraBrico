// Formulários de criação e edição: fotos acumuladas, prévia e remoção.
// Contabiliza também fotos antigas marcadas como "manter".
document.querySelectorAll('.avl-form').forEach((formulario) => {
    const campo = formulario.querySelector('.avl-input-foto');
    const previa = formulario.querySelector('.avl-preview');
    const aviso = formulario.querySelector('.avl-aviso-upload');
    const contador = formulario.querySelector('.avl-contador-fotos');
    if (!campo || !previa || !aviso || !contador) return;

    const limites = { quantidade: 5, porFoto: 2 * 1024 * 1024 };
    const permitidos = new Set(['image/jpeg', 'image/png', 'image/webp']);
    const checkboxes = [...formulario.querySelectorAll('.avl-manter-foto')];
    let selecionadas = [];
    let urls = [];

    const qtdAntigas = () => checkboxes.filter(c => c.checked).length;
    const avisar = (texto = '') => { aviso.textContent = texto; aviso.hidden = !texto; };
    const sincronizar = () => {
        const data = new DataTransfer();
        selecionadas.forEach(f => data.items.add(f));
        campo.files = data.files;
    };
    const redesenhar = () => {
        urls.forEach(u => URL.revokeObjectURL(u));
        urls = [];
        previa.replaceChildren();
        previa.hidden = selecionadas.length === 0;
        contador.textContent = `${qtdAntigas() + selecionadas.length} de 5 fotos na avaliação (${selecionadas.length} nova(s))`;
        selecionadas.forEach((foto, i) => {
            const url = URL.createObjectURL(foto);
            urls.push(url);
            const item = document.createElement('div');
            item.className = 'avl-preview-item';
            const img = document.createElement('img');
            img.src = url;
            img.alt = `Prévia da nova foto ${i + 1}`;
            const botao = document.createElement('button');
            botao.type = 'button';
            botao.className = 'avl-remover-foto';
            botao.textContent = 'Remover';
            botao.addEventListener('click', () => {
                selecionadas.splice(i, 1);
                sincronizar();
                redesenhar();
                avisar();
            });
            item.append(img, botao);
            previa.append(item);
        });
    };
    checkboxes.forEach(c => c.addEventListener('change', () => {
        if (qtdAntigas() + selecionadas.length > limites.quantidade) {
            c.checked = false;
            avisar('O limite total é de cinco fotos. Remova uma nova foto antes de manter esta.');
        } else {
            avisar();
        }
        redesenhar();
    }));
    campo.addEventListener('change', () => {
        let erro = '';
        for (const foto of Array.from(campo.files ?? [])) {
            if (!permitidos.has(foto.type) || foto.size < 1 || foto.size > limites.porFoto) {
                erro = 'As fotos devem ser JPG, PNG ou WebP, com até 2 MB cada.';
                continue;
            }
            if (qtdAntigas() + selecionadas.length >= limites.quantidade) {
                erro = 'O limite total é de cinco fotos. Desmarque ou remova uma imagem.';
                break;
            }
            const duplicada = selecionadas.some(f => f.name === foto.name && f.size === foto.size && f.lastModified === foto.lastModified);
            if (!duplicada) selecionadas.push(foto);
        }
        sincronizar();
        redesenhar();
        avisar(erro);
    });
    formulario.addEventListener('submit', evento => {
        if (qtdAntigas() + selecionadas.length > limites.quantidade || selecionadas.some(f => f.size > limites.porFoto)) {
            evento.preventDefault();
            avisar('Verifique as fotos selecionadas. O máximo é de cinco.');
        }
    });
    window.addEventListener('pagehide', () => urls.forEach(url => URL.revokeObjectURL(url)), { once: true });
    redesenhar();
});

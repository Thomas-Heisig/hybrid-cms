document.querySelectorAll('[data-chronicle-scope] input[name="vorgeschichte"]').forEach((input) => {
    input.addEventListener('change', () => input.form?.requestSubmit());
});

document.querySelectorAll('[data-chronicle-range]').forEach((container) => {
    const sliders = container.querySelector('.atlas-chronicle-sliders');
    const startSlider = container.querySelector('#chronicle-range-from');
    const endSlider = container.querySelector('#chronicle-range-to');
    const start = container.querySelector('[name="von"]');
    const end = container.querySelector('[name="bis"]');
    const output = container.querySelector('[data-chronicle-period]');
    if (!sliders || !startSlider || !endSlider || !start || !end || !output) return;

    const yearLabel = (value) => Number(value) < 0 ? Math.abs(Number(value)) + ' v. Chr.' : value;
    const update = () => {
        startSlider.value = start.value;
        endSlider.value = end.value;
        const minimum = Number(startSlider.min);
        const span = Number(startSlider.max) - minimum;
        const percent = (value) => span > 0 ? (Number(value) - minimum) * 100 / span : 0;
        sliders.style.setProperty('--range-start', `${percent(startSlider.value)}%`);
        sliders.style.setProperty('--range-end', `${percent(endSlider.value)}%`);
        output.textContent = `Ausgewählter Zeitraum: ${yearLabel(start.value)} - ${yearLabel(end.value)}`;
        end.setCustomValidity(start.value && end.value && Number(start.value) > Number(end.value)
            ? 'Das Anfangsjahr muss vor dem Endjahr liegen.' : '');
    };
    startSlider.addEventListener('input', () => {
        start.value = Number(startSlider.value) === 0 ? 1 : startSlider.value;
        update();
    });
    endSlider.addEventListener('input', () => {
        end.value = Number(endSlider.value) === 0 ? 1 : endSlider.value;
        update();
    });
    start.addEventListener('input', update);
    end.addEventListener('input', update);
    sliders.hidden = false;
    update();
});

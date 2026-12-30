const contents = document.querySelector('.reading-side details');
if (contents && matchMedia('(max-width: 800px)').matches) contents.open = false;

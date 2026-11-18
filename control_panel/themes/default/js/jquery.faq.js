
(function($) {
  jQuery.fn.faq = function() {
    return this.each(function() {
      var dl = $(this).addClass('faq2');
      var dt = $('dt', dl).css('cursor', 'pointer');
      var dd = $('dd', dl);

      dt.on('click', function(e) {
        $(this).next().slideToggle();
      });

      $('<a id="faqtop" style="display:none;"></a>').prependTo(dl);

      // Mostrar siempre los elementos
      dd.show();
    });
  };
})(jQuery);

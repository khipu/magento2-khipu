define(
	[
		'jquery',
		'ko',
		'Magento_Checkout/js/view/payment/default',
		'mage/url',
		'Magento_Checkout/js/action/place-order',
		'Khipu_Payment/js/khipu-embedded',
		'Magento_Checkout/js/model/quote',
		'mage/cookies'
	],
	function ($,ko,Component,url,placeOrderAction,khipuEmbedded,quote) {
		'use strict';

		var khipuConfig = (window.checkoutConfig && window.checkoutConfig.payment && window.checkoutConfig.payment.khipu) || {};

		// El form key de la sesión: el que el checkout entrega en su configuración
		// (o el de la página); la cookie queda de respaldo.
		function formKey() {
			return (window.checkoutConfig && window.checkoutConfig.formKey)
				|| window.FORM_KEY
				|| ($.mage && $.mage.cookies ? $.mage.cookies.get('form_key') : null);
		}

		// Total y moneda del carro tal como están ahora en el checkout (cambian
		// con el envío o un cupón, sin recargar la página).
		function totalDelCarro() {
			var totals = quote.totals && quote.totals();
			var total = null;

			if (!totals) {
				return null;
			}
			(totals.total_segments || []).forEach(function (segmento) {
				if (segmento.code === 'grand_total') {
					total = segmento.value;
				}
			});
			if (total === null || total === undefined) {
				total = totals.grand_total;
			}
			// Sin total no hay con qué comparar (Number(null) sería 0).
			if (total === null || total === undefined || total === '') {
				return null;
			}

			return {total: Number(total), currency: totals.quote_currency_code};
		}

		// Un medio con rango de monto (`limit`; en soles: LigoPay hasta 500 y
		// la transferencia manual sobre 500) no se ofrece cuando el total queda
		// fuera. Se compara en céntimos, igual que el servidor
		// (PaymentMethods::outOfRange), que es quien garantiza la regla.
		// Ante cualquier dato que falte, el medio se ofrece.
		function sirveParaElTotal(method, carro) {
			var rango = method.limit;
			var centimos;

			if (!rango || !carro || carro.currency !== rango.currency || !isFinite(carro.total)) {
				return true;
			}

			centimos = Math.round(carro.total * 100);
			if (rango.min !== null && rango.min !== undefined) {
				if (rango.min_inclusive ? centimos < rango.min * 100 : centimos <= rango.min * 100) {
					return false;
				}
			}
			if (rango.max !== null && rango.max !== undefined) {
				if (rango.max_inclusive ? centimos > rango.max * 100 : centimos >= rango.max * 100) {
					return false;
				}
			}

			return true;
		}

		return Component.extend({
									defaults: {
										template: 'Khipu_Payment/payment/simplified',
										redirectAfterPlaceOrder: false
									},

									initialize: function () {
										this._super();

										var self = this;

										// Medios de Khipu activos: [{id, title}], en el orden de la tabla.
										// Sin tabla conectada (recién actualizado desde 2.7.x) llega
										// vacío: se muestra el botón único de siempre, con id '' para
										// que el cobro se cree sin restricción de medio. Con tabla
										// conectada nunca se cae al botón único, aunque no quede
										// ningún medio para este monto.
										this.allKhipuMethods = (khipuConfig.methods && khipuConfig.methods.length)
											? khipuConfig.methods
											: (khipuConfig.configured ? [] : [{id: '', title: this.getTitle()}]);

										// Los que sirven para el total actual: se recalcula cada vez
										// que cambian los totales del checkout.
										this.khipuMethods = ko.pureComputed(function () {
											var carro = totalDelCarro();

											return self.allKhipuMethods.filter(function (method) {
												return sirveParaElTotal(method, carro);
											});
										});

										// Parte con el primer medio elegido: si Magento selecciona
										// `simplified` por su cuenta (único método o selección
										// restaurada), el pedido sale con el medio que se ve marcado.
										this.selectedKhipuMethod = ko.observable(this.primerMedio());

										// Si el medio elegido deja de ofrecerse (el total salió de
										// su rango), se elige el primero que quede.
										this.khipuMethods.subscribe(function (methods) {
											var sigue = methods.some(function (method) {
												return method.id === self.selectedKhipuMethod();
											});

											if (!sigue) {
												self.selectedKhipuMethod(self.primerMedio());
											}
										});
										return this;
									},

									// Id del primer medio que se ofrece, o null si no queda ninguno.
									primerMedio: function () {
										var methods = this.khipuMethods();

										return methods.length ? methods[0].id : null;
									},

									getCode: function() {
										return 'simplified';
									},

									isActive: function() {
										return true;
									},

									selectKhipuMethod: function (method) {
										this.selectedKhipuMethod(method.id);
										this.selectPaymentMethod();
										return true;
									},

									isKhipuMethodChecked: function (id) {
										return this.isChecked() === this.getCode() && this.selectedKhipuMethod() === id;
									},

									// Con más de un medio, los radios se muestran aunque `simplified`
									// sea el único método de Magento.
									isKhipuRadioVisible: function () {
										return this.isRadioButtonVisible() || this.khipuMethods().length > 1;
									},

									getData: function () {
										return {
											method: this.getCode(),
											additional_data: {
												khipu_payment_method: this.selectedKhipuMethod()
											}
										};
									},

									afterPlaceOrder: function (quoteId) {
										var request = $.ajax({
																 url: url.build('khipupayment/payment/placeOrder'),
																 type: 'POST',
																 dataType: 'json',
																 data: {quote_id: quoteId, form_key: formKey()}
															 });

										request.done(function (response) {
											if (response.status) {
												if (response.mode === 'embedded') {
													// payment_url es la URL del medio en Khipu: el respaldo
													// si el modal no puede atender el pago.
													khipuEmbedded.open(response.payment_id, response.payment_url, response.cancel_url);
												} else {
													window.location.replace(response.payment_url);
												}
											} else {
												if(confirm(response.reason)) {
													// cancel_url es la página de fallo con el token del pedido.
													window.location.replace(
														typeof response.cancel_url === 'string'
															&& response.cancel_url.indexOf(window.location.origin + '/') === 0
															? response.cancel_url
															: url.build('/checkout/onepage/failure')
													);
												}
											}
										});
									}
								});
	}
);

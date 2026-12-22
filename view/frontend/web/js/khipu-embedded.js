define([
    'mage/url',
    'Magento_Checkout/js/model/full-screen-loader',
    'Magento_Ui/js/modal/alert',
    'mage/translate'
], function (url, fullScreenLoader, alert, $t) {
    'use strict';

    // Pago embebido: abre Khipu Web (kws.js) en un modal dentro del checkout. Vale
    // igual para la transferencia simplificada y el QR (LigoPay, NAVE): el cobro
    // ya viene creado con su medio y acá solo se abre por su id.
    //
    // Si el modal no puede atender el pago, el comprador no pierde el pedido:
    // - Khipu Web no carga o falla al iniciar: va directo a la URL del medio en el
    //   sitio de Khipu (fallbackUrl), como en el modo redirección.
    // - Khipu Web termina sin un pago (un error o un abandono del comprador) y
    //   sin indicar a dónde ir (exitUrl): va a la URL de cancelación del pedido
    //   (cancelUrl, la página checkout/onepage/failure con el token del pedido),
    //   sin avisos acá. failure consulta el cobro en Khipu y deja en el carrito un
    //   solo mensaje según su estado real: "tu pedido fue cancelado, puedes
    //   intentar de nuevo", o "no pudimos cancelar tu pago; si ya pagaste…". Así
    //   el comprador nunca lee que reintente antes de saberse si pagó. Si Khipu
    //   indica un exitUrl, manda ese.

    // Orden de los resultados de KWS. El mejor visto nunca baja: al cerrar con la X,
    // KWS informa USER_CANCELED (un ERROR) aunque antes haya informado WARNING, y
    // ese pago todavía puede confirmarse.
    var RANGOS = {OK: 3, WARNING: 2, CONTINUE: 2, ERROR: 1};

    // Una sola salida por compra: una segunda navegación aborta la primera, y si esa
    // primera era la que restauraba el carro, el cliente cae en la página de error
    // por defecto de Magento con la orden ya cancelada.
    var saliendo = false;
    var avisoMostrado = false;

    function salir(destino) {
        if (saliendo) {
            return;
        }
        saliendo = true;
        window.location.replace(destino);
    }

    function ir(ruta) {
        salir(url.build(ruta));
    }

    // Página de fallo del pedido. cancelUrl viene del servidor con el token del
    // pedido; solo se usa si es de este mismo sitio.
    var urlDeCancelacion = null;

    function esDeEsteSitio(destino) {
        return typeof destino === 'string' && destino.indexOf(window.location.origin + '/') === 0;
    }

    function irAFallo() {
        if (esDeEsteSitio(urlDeCancelacion)) {
            salir(urlDeCancelacion);
            return;
        }
        ir('checkout/onepage/failure');
    }

    // Solo se navega a una URL https: viene de la respuesta del servidor, pero no
    // se confía en ella más de lo necesario.
    function urlValida(destino) {
        return typeof destino === 'string' && /^https:\/\//i.test(destino);
    }

    // Khipu Web no se pudo abrir. Con respaldo, el comprador paga en el sitio de
    // Khipu; sin él, aviso y a failure.
    function sinKhipuWeb(fallbackUrl) {
        if (avisoMostrado || saliendo) {
            return;
        }
        if (urlValida(fallbackUrl)) {
            salir(fallbackUrl);

            return;
        }
        avisoMostrado = true;
        fullScreenLoader.stopLoader();
        alert({
            content: $t('No pudimos cargar el pago de Khipu. Intenta nuevamente o elige otro medio de pago.'),
            actions: {
                always: function () {
                    irAFallo();
                }
            }
        });
    }

    return {
        /**
         * @param {String} paymentId   id del cobro en Khipu
         * @param {String} fallbackUrl URL del medio en el sitio de Khipu (la misma
         *                             a la que se iría en modo redirección)
         * @param {String} cancelUrl   página de fallo del pedido, con su token
         */
        open: function (paymentId, fallbackUrl, cancelUrl) {
            var mejorRango = 0;

            urlDeCancelacion = cancelUrl || null;

            // Sin id de cobro no hay nada que abrir: no dejar al cliente en un checkout muerto.
            if (!paymentId) {
                sinKhipuWeb(fallbackUrl);
                return;
            }

            // Sin límite de tiempo: Magento define waitSeconds: 0. Solo un error
            // real de carga termina en sinKhipuWeb.
            fullScreenLoader.startLoader();

            require(['khipu-kws'], function (Khipu) {
                if (!Khipu) {
                    sinKhipuWeb(fallbackUrl);
                    return;
                }
                fullScreenLoader.stopLoader();

                // Si KWS falla al iniciar, el cliente no debe quedar en un checkout muerto.
                try {
                    // KWS puede llamar a este callback más de una vez por la misma
                    // operación: solo se acumula lo visto, y se decide al cerrar.
                    new Khipu().startOperation(paymentId, function (result) {
                        var rango = RANGOS[result && result.result] || 0;

                        if (rango > mejorRango) {
                            mejorRango = rango;
                        }
                    }, {
                        modal: true,
                        modalOptions: {maxWidth: 450, maxHeight: 860},
                        options: {
                            style: {primaryColor: '#8347AD'},
                            skipExitPage: false
                        },
                        // Se llama al cerrarse el modal, después de que el cliente vio la
                        // pantalla de resultado de khenshin. exitUrl viene cuando khenshin
                        // lo manda a otra página.
                        closeCallback: function (exitUrl) {
                            if (mejorRango >= RANGOS.WARNING) {
                                ir('checkout/onepage/success');
                            } else if (exitUrl) {
                                // Khipu ya decidió a dónde va el comprador (por
                                // ejemplo, su botón de transferencia manual).
                                salir(exitUrl);
                            } else {
                                irAFallo();
                            }
                        }
                    });
                } catch (e) {
                    sinKhipuWeb(fallbackUrl);
                }
            }, function () {
                sinKhipuWeb(fallbackUrl);
            });
        }
    };
});

<?php
    session_start();
?>
<?php if(isset($_SESSION["user"])){
    $usuario = $_SESSION["user"]; ?>


<html>
    <head>
        <title>Editar Pedido</title>
        <script src="https://code.jquery.com/jquery-3.6.0.min.js" integrity="sha256-/xUj+3OJU5yExlq6GSYGSHk7tPXikynS7ogEvDej/m4=" crossorigin="anonymous"></script>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.0/dist/css/bootstrap.min.css" integrity="sha384-B0vP5xmATw1+K9KRQjQERJvTumQW0nPEzvF6L/Z6nronJ3oUOFUFpCjEUQouq2+l" crossorigin="anonymous">
        <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.0/dist/js/bootstrap.min.js" integrity="sha384-+YQ4JLhjyBLPDQt//I+STsc9iw4uQqACwlvpslubQzn4u2UU2UFM80nGisd026JF" crossorigin="anonymous"></script>
        <link rel="stylesheet" href="/css/style.css">
        
    </head>
    <body>
        <?php
            $datos_cliente = GetDataCliente();
            $productos = getProductosPedido($datos_cliente["id_cliente"]);
        ?>
            <script src="/js/js.js"></script>
            <div class="d-flex justify-content-center header">
                <h2>Editando pedido de <?php echo $datos_cliente["nombre"]; ?></h2>
            </div>
            <div  class="container"><a href="../inicio.php" class="btn btn-primary d-flex justify-content-center">Volver</a></div>
            <form action="/controller/procesar_pedido_editado.php" method="post" id="products_list">
                <div class="container">
                    <div class="row tablaProductos">
                        <div class="col-sm bordeColumnas">
                            <?php CargarProductos(1,$productos); ?>
                        </div>

                        <div class="col-sm bordeColumnas">
                            <?php CargarProductos(2,$productos); ?>
                            <div>
                                <input class="form-control quantity" style="visibility:hidden;" type="text" id="data_id_cliente" name="data_id_cliente" value="<?php echo $datos_cliente["id_cliente"]."|".$productos["id_pedido"] ?>">
                            </div>
                        </div>    
                    </div>
                    <script type="text/javascript">
                        $("input[type=number]").focus(function(){	   
                            this.select();
                        });
                    </script>
                    <div class="d-flex justify-content-center">
                        <button type="button" class="btn btn-success btn-lg" type="submit" value="Submit" onclick="enviarPedido()">Editar Pedido</button>
                    </div>
                </div>
            </form>
            <script type="text/javascript">
                var frm = $('#products_list');

                frm.submit(function (e) {

                    e.preventDefault();

                    $.ajax({
                        type: frm.attr('method'),
                        url: frm.attr('action'),
                        data: frm.serialize(),
                        success: function (data) {
                            console.log(data);
                            if(data == 1){
                                alert('Pedido editado correctamente.');
                                window.location.replace("../inicio.php");
                            } else if(data == 0) {
                                alert('Ha ocurrido un error, intente nuevamente.');
                                window.location.replace("../inicio.php");
                            } else if(data == 99) {
                                alert('Se ha eliminado el pedido');
                                window.location.replace("../inicio.php");
                            }  else if(data == 1234) {
                                alert('asdasddas');
                                window.location.replace("../inicio.php");
                            }
                        },
                        error: function (data) {
                            console.log('An error occurred.');
                            console.log(data);
                        },
                    });
                });
            </script>
    </body>
</html>
<?php } else {
    header("Location: /index.php");
    exit();
} ?>

<?php 

    function CargarProductos($columna,$productos){
        $usuario = $_SESSION["user"];
        require_once("../config.php");
        // Create connection
        $conn = connect_to_database();

        $rows = "";
        $cliente_pedido = array();
        $producto_slug_nombre = array();
        $cliente_id_nombre = array();
        $result = db_query(
            $conn,
            'SELECT * FROM producto WHERE columna = ? AND usuario = ? ORDER BY pos ASC',
            [$columna, $usuario]
        );
        while ($obj = $result->fetchObject()) {
                if($obj->slug != "xxxxx"){
                    if(isset($productos[$obj->slug])){
                        echo '
                        <div>
                            <input class="form-control quantity" type="number" min="0" max="999" id="'.$obj->slug.'" name="'.$obj->slug.'" value="'.$productos[$obj->slug].'">
                            <label for="'.$obj->slug.'">'.$obj->nombre.'</label>
                        </div>
                        ';
                        ;
                    } else {
                        echo '
                        <div>
                            <input class="form-control quantity" type="number" min="0" max="999" id="'.$obj->slug.'" name="'.$obj->slug.'" value="0">
                            <label for="'.$obj->slug.'">'.$obj->nombre.'</label>
                        </div>
                        ';
                    
                    }
                } else {
                    echo '<br>';
                }
                
            }
    }

    function GetDataCliente(){
        $usuario = $_SESSION["user"];
        if(isset($_POST['clients_list'])){
            $id_cliente = $_POST['clients_list'];
            
            require_once("../config.php");
            // Create connection
            $conn = connect_to_database();
            $result = db_query(
                $conn,
                'SELECT nombre FROM cliente WHERE id_cliente = ? AND usuario = ?',
                [$id_cliente, $usuario]
            );
            $nombreCliente = $result->fetchColumn();
            $DataCliente = array("nombre" => $nombreCliente, "id_cliente" => $id_cliente);

            return $DataCliente;            
        }
        else {
            return "Sin cliente seleccionado";
        }
    }

    function getProductosPedido($id_cliente){
        $usuario = $_SESSION["user"];
        if(isset($id_cliente)){
            
            require_once("../config.php");
            // Create connection
            $conn = connect_to_database();
            $ProductosPedido = [];
            $id_pedido = db_query(
                $conn,
                'SELECT id_pedido FROM pedido WHERE fk_cliente = ? AND fecha = ? AND usuario = ?',
                [$id_cliente, getActualDate(), $usuario]
            )->fetchColumn();

            if ($id_pedido !== false) {
                $result = db_query(
                    $conn,
                    'SELECT slug_producto, cantidad FROM detalle WHERE fk_pedido = ? AND usuario = ?',
                    [$id_pedido, $usuario]
                );
                while ($obj = $result->fetchObject()) {
                    $ProductosPedido[$obj->slug_producto] = $obj->cantidad;
                }
            }

            $ProductosPedido['id_pedido'] = $id_pedido === false ? null : $id_pedido;

            return $ProductosPedido;     
        }
        else {
            return "Sin cliente seleccionado";
        }
    }

    function getActualDate(){
        $date = new DateTime(date('d-M-Y H:i:s'));
        $date->setTimezone(new DateTimeZone("America/Costa_Rica"));
    
    
        return strval($date->format('d-M-Y'));
    }
?>

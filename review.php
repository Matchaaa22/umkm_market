<?php
require_once 'functions.php';require_role('customer');verify_csrf();
$pid=(int)($_POST['product_id']??0);$rating=max(1,min(5,(int)($_POST['rating']??5)));$comment=trim($_POST['comment']??'');
$st=$pdo->prepare("SELECT id FROM products WHERE id=?");$st->execute([$pid]);
if(!$st->fetch()||$comment===''){flash('Ulasan tidak valid.','danger');redirect('index.php');}
$pdo->prepare("INSERT INTO reviews(product_id,user_id,rating,comment) VALUES(?,?,?,?)")->execute([$pid,current_user()['id'],$rating,$comment]);
flash('Terima kasih atas ulasan kamu.');redirect("product.php?id=$pid");

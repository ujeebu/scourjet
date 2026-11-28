<!DOCTYPE <?php echo $this->viewDocType;?>>
<html lang="<?php echo $this->viewLang;?>">
  
  <head>
    <meta http-equiv="content-type" content="text/html;charset=<?php echo $this->viewCharSet;?>" />
    <?php echo $this->viewScripts;?>
    <?php echo $this->viewStyleSheets;?>
    <title><?php echo $this->viewTitle;?></title>
  </head>
  
  <body>
    <?php echo $this->viewContent ;?>
  </body>

</html>

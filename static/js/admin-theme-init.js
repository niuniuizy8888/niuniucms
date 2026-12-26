/* 主题防闪烁：在 <head> 里同步加载，首帧前恢复用户偏好（不要加 defer/async） */
try{if(localStorage.getItem('nncms_theme')==='dark')document.documentElement.setAttribute('data-theme','dark');}catch(e){}
